<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\LiveChange;
use App\Shared\Application\RealtimeTokens;
use App\Shared\Infrastructure\Realtime\StagedLiveChanges;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\RecordingRealtimePublisher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/**
 * What changed reaches every open screen once, and only once the unit of work that changed it has committed
 * (docs/SPEC.md § 7, 2026-09-17): a screen reloading on the message must read the new row, and a refused change
 * must say nothing.
 */
#[CoversClass(StagedLiveChanges::class)]
final class StagedLiveChangesTest extends TestCase
{
    private RecordingRealtimePublisher $publisher;
    private InMemoryUsers $users;
    private RequestStack $requests;
    private StagedLiveChanges $changes;
    private User $nadia;
    private Uuid $company;

    protected function setUp(): void
    {
        $this->publisher = new RecordingRealtimePublisher();
        $this->users = new InMemoryUsers();
        $this->requests = new RequestStack();
        $this->changes = new StagedLiveChanges($this->publisher, $this->users, $this->requests, ['support_grant', 'company']);
        $this->nadia = new User(Email::fromString('nadia@example.test'), 'Nadia Belkacem', 'fr', new \DateTimeImmutable());
        $this->users->save($this->nadia);
        $this->company = Uuid::v7();
    }

    public function testAChangeWaitsForTheUnitOfWorkToCommitThenReachesTheCompanysChannel(): void
    {
        $customer = Uuid::v7();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('customer', $customer, 'customer.revised', $this->nadia->getId(), $this->company));
        self::assertSame([], $this->publisher->pushed, 'nothing is said before the commit');

        $this->changes->commit();

        self::assertSame([[
            'channel' => 'company:'.$this->company->toRfc4122(),
            'data' => [
                'type' => 'changed',
                'kind' => 'customer',
                'id' => $customer->toRfc4122(),
                'action' => 'customer.revised',
                'actor' => ['id' => $this->nadia->getId()->toRfc4122(), 'name' => 'Nadia Belkacem'],
                'origin' => null,
            ],
        ]], $this->publisher->pushed);
    }

    public function testANestedUnitOfWorkSaysNothingUntilTheOutermostCommits(): void
    {
        $this->changes->begin();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('invoice', Uuid::v7(), 'invoice.issued', null, $this->company));
        $this->changes->commit();
        self::assertSame([], $this->publisher->pushed);

        $this->changes->commit();
        self::assertCount(1, $this->publisher->pushed);
    }

    public function testARolledBackUnitOfWorkSaysNothingAndTheNextOneStartsClean(): void
    {
        $this->changes->begin();
        $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', null, $this->company));
        $this->changes->rollBack();
        $this->changes->begin();
        $this->changes->commit();

        self::assertSame([], $this->publisher->pushed);
    }

    /** A row put back in a unit of its own and refused says nothing, while what the unit around it changed is said. */
    public function testAnInnerUnitRolledBackTakesBackOnlyWhatItStaged(): void
    {
        [$outer, $refused, $after] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        $this->changes->begin();
        $this->changes->stage(new LiveChange('product', $outer, 'product.updated', null, $this->company));
        $this->changes->begin();
        $this->changes->stage(new LiveChange('product', $refused, 'product.updated', null, $this->company));
        $this->changes->rollBack();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('product', $after, 'product.updated', null, $this->company));
        $this->changes->commit();
        self::assertSame([], $this->publisher->pushed);
        $this->changes->commit();

        self::assertSame([$outer->toRfc4122(), $after->toRfc4122()], \array_map(static fn (array $push): ?string => self::told($push)[2], $this->publisher->pushed));
    }

    /** The refused unit's eleventh change folded what the outer unit had staged: those are said one by one again. */
    public function testAnInnerUnitRolledBackUndoesTheBulkItMade(): void
    {
        $kept = \array_map(static fn (): Uuid => Uuid::v7(), range(1, 8));
        $this->changes->begin();
        foreach ($kept as $id) {
            $this->changes->stage(new LiveChange('product', $id, 'product.updated', null, $this->company));
        }
        $this->changes->begin();
        for ($i = 0; $i < 5; ++$i) {
            $this->changes->stage(new LiveChange('product', Uuid::v7(), 'product.updated', null, $this->company));
        }
        $this->changes->rollBack();
        $this->changes->commit();

        self::assertSame(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $kept), \array_map(static fn (array $push): mixed => $push['data']['id'], $this->publisher->pushed));
    }

    public function testAChangeStagedOutsideAUnitOfWorkIsNotADataChangeAndIsDropped(): void
    {
        $this->changes->stage(new LiveChange('user', $this->nadia->getId(), 'login.succeeded', $this->nadia->getId(), $this->company));
        $this->changes->begin();
        $this->changes->commit();

        self::assertSame([], $this->publisher->pushed);
    }

    public function testTheSameChangeTwiceInOneUnitIsSaidOnceAndDistinctChangesInOrder(): void
    {
        $invoice = Uuid::v7();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('invoice', $invoice, 'invoice.payment_recorded', null, $this->company));
        $this->changes->stage(new LiveChange('invoice', $invoice, 'invoice.payment_recorded', null, $this->company));
        $this->changes->stage(new LiveChange('invoice', $invoice, 'invoice.revised', null, $this->company));
        $this->changes->commit();

        self::assertSame(['invoice.payment_recorded', 'invoice.revised'], \array_map(static fn (array $push) => $push['data']['action'], $this->publisher->pushed));
    }

    /**
     * A file of a thousand rows, or any other write of many records, says so once per kind and action: a screen reads
     * its list again once, not a thousand times, and the actor's name is read once.
     */
    public function testManyChangesOfOneKindAreSaidOnceAsABulkChange(): void
    {
        $this->changes->begin();
        for ($i = 0; $i < 11; ++$i) {
            $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', $this->nadia->getId(), $this->company));
        }
        $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.revised', $this->nadia->getId(), $this->company));
        $this->changes->commit();

        self::assertSame([
            ['kind' => 'customer', 'id' => null, 'action' => 'customer.created', 'bulk' => true, 'count' => 11],
            ['kind' => 'customer', 'id' => 'one', 'action' => 'customer.revised', 'bulk' => null, 'count' => null],
        ], \array_map(static fn (array $push): array => ['kind' => $push['data']['kind'], 'id' => null === $push['data']['id'] ? null : 'one', 'action' => $push['data']['action'], 'bulk' => $push['data']['bulk'] ?? null, 'count' => $push['data']['count'] ?? null], $this->publisher->pushed));
        self::assertSame(['id' => $this->nadia->getId()->toRfc4122(), 'name' => 'Nadia Belkacem'], $this->publisher->pushed[0]['data']['actor']);
        self::assertSame(1, $this->users->reads, 'the actor is read once for the commit');
    }

    public function testTenChangesAreStillSaidOneByOneAndADeletionIsNeverFolded(): void
    {
        $this->changes->begin();
        for ($i = 0; $i < 10; ++$i) {
            $this->changes->stage(new LiveChange('vendor', Uuid::v7(), 'vendor.created', null, $this->company));
        }
        for ($i = 0; $i < 12; ++$i) {
            $this->changes->stage(new LiveChange('vendor', Uuid::v7(), 'vendor.deleted', null, $this->company));
        }
        $this->changes->commit();

        self::assertCount(22, $this->publisher->pushed, 'an open editor is told its own record is gone');
        self::assertSame([], array_filter(array_column(array_column($this->publisher->pushed, 'data'), 'bulk')));
    }

    /** A company's change said to its screens and to each of its members is one change to the operators. */
    public function testThePlatformHearsOnceWhatIsSaidToManyPeople(): void
    {
        $this->changes->begin();
        $this->changes->stage(new LiveChange('company', $this->company, 'company.suspended', $this->nadia->getId(), $this->company));
        for ($i = 0; $i < 3; ++$i) {
            $this->changes->stage(new LiveChange('company', $this->company, 'company.suspended', null, null, forUserId: Uuid::v7()));
        }
        $this->changes->stage(new LiveChange('company', Uuid::v7(), 'company.suspended', null, null, forUserId: Uuid::v7()));
        $this->changes->commit();

        $channels = array_column($this->publisher->pushed, 'channel');
        self::assertCount(2, array_keys($channels, 'platform', true), 'one for each company');
        self::assertCount(5, array_diff($channels, ['platform']), 'the company and each person still hear theirs');
    }

    public function testWhatThePlatformShowsAlsoReachesItsOperatorsByKindAloneAndNothingElseDoes(): void
    {
        // Operators hold no standing access: the platform hears that a grant or a company changed, never who did it,
        // nor anything of a company's own records.
        $grant = Uuid::v7();
        $this->requests->push(new Request(server: ['HTTP_X_TAB' => 'tab-1']));
        $this->changes->begin();
        $this->changes->stage(new LiveChange('support_grant', $grant, 'support_access.granted', $this->nadia->getId(), $this->company));
        $this->changes->stage(new LiveChange('invoice', Uuid::v7(), 'invoice.issued', $this->nadia->getId(), $this->company));
        $this->changes->commit();

        $platform = array_values(array_filter($this->publisher->pushed, static fn (array $push): bool => 'platform' === $push['channel']));
        self::assertSame([[
            'channel' => 'platform',
            'data' => ['type' => 'changed', 'kind' => 'support_grant', 'id' => $grant->toRfc4122(), 'action' => 'support_access.granted', 'actor' => null, 'origin' => null],
        ]], $platform);
        self::assertCount(3, $this->publisher->pushed, 'the company still hears both');
        self::assertCount(2, $this->changes->saidHere(), 'the tab is answered once per change');
    }

    public function testWhatBelongsToNoCompanyReachesItsActorsOwnChannelAndWhatHasNeitherReachesNobody(): void
    {
        $this->changes->begin();
        $this->changes->stage(new LiveChange('setting', Uuid::v7(), 'setting.changed', $this->nadia->getId(), null));
        $this->changes->stage(new LiveChange('setting', Uuid::v7(), 'setting.changed', null, null));
        $this->changes->commit();

        self::assertSame(['user:'.$this->nadia->getId()->toRfc4122()], array_column($this->publisher->pushed, 'channel'));
    }

    /**
     * What is a person's own reaches that person, not whoever changed it (an operator ending their sessions), and the
     * tab that asked keeps nothing of it for its answer: it is for the person's other screens.
     */
    public function testWhatIsAPersonsOwnReachesTheirChannelAndIsNotAnsweredToTheTabThatAsked(): void
    {
        $operator = Uuid::v7();
        $request = new Request();
        $request->headers->set('X-Tab', 'tab-op');
        $this->requests->push($request);
        $this->changes->begin();
        $this->changes->stage(new LiveChange('session', null, 'session.ended', $operator, null, forUserId: $this->nadia->getId()));
        $this->changes->stage(new LiveChange('session', null, 'session.ended', $operator, null, forUserId: $this->nadia->getId()));
        $this->changes->commit();

        self::assertSame(['user:'.$this->nadia->getId()->toRfc4122()], array_column($this->publisher->pushed, 'channel'));
        self::assertSame([], $this->changes->saidHere());
    }

    /**
     * A platform setting moved is said to every person on the installation's channel, which every person's token
     * carries, operators included: by kind alone, naming no record and no one, and not again on the platform's channel
     * though /platform shows it. The tab that changed it is named so it hears itself once, through its answer.
     */
    public function testWhatIsSaidToEveryoneReachesTheInstallationsChannelAloneByKindAlone(): void
    {
        $changes = new StagedLiveChanges($this->publisher, $this->users, $this->requests, ['platform_setting']);
        $request = new Request();
        $request->headers->set('X-Tab', 'tab-op');
        $this->requests->push($request);
        $changes->begin();
        $changes->stage(LiveChange::everyone('platform_setting', 'platform_setting.changed'));
        $changes->commit();
        $this->requests->pop();

        self::assertSame([[
            'channel' => RealtimeTokens::INSTALLATION,
            'data' => ['type' => 'changed', 'kind' => 'platform_setting', 'id' => null, 'action' => 'platform_setting.changed', 'actor' => null, 'origin' => 'tab-op'],
        ]], $this->publisher->pushed);
        self::assertSame([['kind' => 'platform_setting', 'id' => null, 'action' => 'platform_setting.changed']], $changes->saidHere());
    }

    public function testTheTabThatMadeTheChangeIsNamedSoItCanIgnoreItsOwnEchoAndAnUnreadableTabIsNot(): void
    {
        foreach (['0f8c2b1e-tab-7' => '0f8c2b1e-tab-7', str_repeat('a', 65) => null, 'tab id; drop' => null] as $header => $origin) {
            $request = new Request();
            $request->headers->set('X-Tab', $header);
            $this->requests->push($request);
            $this->changes->begin();
            $this->changes->stage(new LiveChange('vendor', Uuid::v7(), 'vendor.created', null, $this->company));
            $this->changes->commit();
            $this->requests->pop();

            $pushed = array_pop($this->publisher->pushed);
            self::assertNotNull($pushed, $header);
            self::assertSame($origin, $pushed['data']['origin'], $header);
        }
    }

    public function testAnActorWhoCannotBeFoundIsNamedByIdOnly(): void
    {
        $stranger = Uuid::v7();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('product', Uuid::v7(), 'product.created', $stranger, $this->company));
        $this->changes->commit();

        self::assertSame(['id' => $stranger->toRfc4122(), 'name' => null], $this->publisher->pushed[0]['data']['actor']);
    }

    /**
     * The tab that made a request hears its own changes in the answer, as every other tab hears them through the
     * connection: what the request said is kept for that answer, a later unit rolled back takes none of it away, and
     * the next request starts with nothing.
     */
    public function testWhatARequestSaidIsKeptForItsAnswerUntilTheNextRequest(): void
    {
        $request = new Request();
        $request->headers->set('X-Tab', 'tab-1');
        $this->requests->push($request);
        $customer = Uuid::v7();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('customer', $customer, 'customer.revised', $this->nadia->getId(), $this->company));
        $this->changes->commit();
        $this->changes->begin();
        for ($i = 0; $i < 11; ++$i) {
            $this->changes->stage(new LiveChange('product', Uuid::v7(), 'product.created', $this->nadia->getId(), $this->company));
        }
        $this->changes->commit();
        $this->changes->begin();
        $this->changes->stage(new LiveChange('vendor', Uuid::v7(), 'vendor.created', null, $this->company));
        $this->changes->rollBack();

        self::assertSame([
            ['kind' => 'customer', 'id' => $customer->toRfc4122(), 'action' => 'customer.revised'],
            ['kind' => 'product', 'id' => null, 'action' => 'product.created', 'bulk' => true, 'count' => 11],
        ], $this->changes->saidHere());

        $this->changes->reset();
        self::assertSame([], $this->changes->saidHere());
    }

    public function testARequestNamingNoTabKeepsNothingForItsAnswer(): void
    {
        $this->requests->push(new Request());
        $this->changes->begin();
        $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.revised', null, $this->company));
        $this->changes->commit();

        self::assertCount(1, $this->publisher->pushed);
        self::assertSame([], $this->changes->saidHere(), 'only a tab of the app reads its own changes from the answer');
    }

    /**
     * A file of thousands of rows is one unit of work on the import worker: what it stages until its commit stays a
     * few changes per kind and action, not one per record, which held 1.6 KB a record until the file ended.
     */
    public function testAUnitOfManyRecordsHoldsAFewChangesNotOnePerRecord(): void
    {
        $records = \array_map(static fn (): Uuid => Uuid::v7(), range(1, 10_000));
        $this->changes->begin();
        gc_collect_cycles();
        $before = memory_get_usage();
        foreach ($records as $record) {
            $this->changes->stage(new LiveChange('product', $record, 'product.created', $this->nadia->getId(), $this->company));
        }
        $held = memory_get_usage() - $before;
        $this->changes->commit();

        self::assertLessThan(2 * 1024 * 1024, $held, 'held while the unit runs');
        self::assertSame([['bulk' => true, 'count' => 10_000]], \array_map(static fn (array $push): array => ['bulk' => $push['data']['bulk'] ?? null, 'count' => $push['data']['count'] ?? null], $this->publisher->pushed));
    }

    public function testAUnitAfterOneThatFoldedStartsFromNothing(): void
    {
        $this->changes->begin();
        for ($i = 0; $i < 15; ++$i) {
            $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', null, $this->company));
        }
        $this->changes->commit();
        $this->changes->begin();
        for ($i = 0; $i < 3; ++$i) {
            $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', null, $this->company));
        }
        $this->changes->rollBack();
        $this->changes->begin();
        for ($i = 0; $i < 3; ++$i) {
            $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', null, $this->company));
        }
        $this->changes->commit();

        self::assertSame([15, null, null, null], \array_map(static fn (array $push): ?int => self::told($push)[4], $this->publisher->pushed));
    }

    /**
     * Folding while staging says exactly what folding at the commit said: the same pushes, in the same order, with the
     * same counts, and the same answer to the tab, whatever the kinds, actions, repeats and deletions staged.
     */
    public function testFoldingWhileStagingSaysWhatFoldingAtTheCommitSaid(): void
    {
        $this->requests->push(new Request(server: ['HTTP_X_TAB' => 'tab-1']));
        $companies = [$this->company, Uuid::v7()];
        $records = \array_map(static fn (): Uuid => Uuid::v7(), range(1, 14));
        $actions = ['product.created', 'product.updated', 'product.deleted', 'vendor.created'];
        mt_srand(20261209);
        for ($round = 0; $round < 300; ++$round) {
            // Some rounds keep to one group, so groups pass ten and a record comes again after its group folded.
            $length = [0, 10, 11, 12, 25][$round % 5] + mt_rand(0, 40);
            $groups = 0 === $round % 3 ? 1 : 2;
            $sequence = [];
            for ($i = 0; $i < $length; ++$i) {
                $action = $actions[mt_rand(0, 1 === $groups ? 0 : 3)];
                $sequence[] = new LiveChange(strstr($action, '.', true) ?: $action, 0 === mt_rand(0, 9) ? null : $records[mt_rand(0, 13)], $action, 1 === $groups || 0 === mt_rand(0, 2) ? $this->nadia->getId() : null, $companies[1 === $groups ? 0 : mt_rand(0, 1)]);
            }
            $from = \count($this->publisher->pushed);
            $this->changes->reset();
            $this->changes->begin();
            $this->changes->begin();
            foreach ($sequence as $change) {
                $this->changes->stage($change);
            }
            $this->changes->commit();
            $this->changes->commit();

            [$pushes, $said] = self::foldedAtTheCommit($sequence);
            self::assertSame($pushes, \array_map(self::told(...), \array_slice($this->publisher->pushed, $from)), "round $round");
            self::assertSame($said, $this->changes->saidHere(), "round $round");
        }
    }

    /** Units within units, some rolled back, say what the changes left standing say when one unit staged them all. */
    public function testNestedUnitsSayWhatTheirStandingChangesSayInOneUnit(): void
    {
        $this->requests->push(new Request(server: ['HTTP_X_TAB' => 'tab-1']));
        $records = \array_map(static fn (): Uuid => Uuid::v7(), range(1, 14));
        $actions = ['product.created', 'product.updated', 'product.deleted'];
        mt_srand(20261222);
        for ($round = 0; $round < 200; ++$round) {
            $before = \count($this->publisher->pushed);
            $this->changes->reset();
            $this->changes->begin();
            // What stands so far, and how much of it stood when each unit still open began.
            $standing = [];
            $from = [];
            for ($i = 0; $i < 80; ++$i) {
                $what = mt_rand(0, 9);
                if (0 === $what) {
                    $this->changes->begin();
                    $from[] = \count($standing);
                } elseif (1 === $what && [] !== $from) {
                    $this->changes->rollBack();
                    $standing = \array_slice($standing, 0, array_pop($from));
                } elseif (2 === $what && [] !== $from) {
                    $this->changes->commit();
                    array_pop($from);
                } else {
                    $action = $actions[0 === $round % 2 ? 0 : mt_rand(0, 2)];
                    $change = new LiveChange('product', $records[mt_rand(0, 13)], $action, $this->nadia->getId(), $this->company);
                    $this->changes->stage($change);
                    $standing[] = $change;
                }
            }
            for ($open = \count($from); $open >= 0; --$open) {
                $this->changes->commit();
            }

            [$pushes, $said] = self::foldedAtTheCommit($standing);
            self::assertSame($pushes, \array_map(self::told(...), \array_slice($this->publisher->pushed, $before)), "round $round");
            self::assertSame($said, $this->changes->saidHere(), "round $round");
        }
    }

    /**
     * @param array{channel: string, data: array<string, mixed>} $push
     *
     * @return array{string, string, ?string, string, ?int} the channel, kind, record, action and count a push says
     */
    private static function told(array $push): array
    {
        $data = $push['data'];
        $text = static fn (mixed $value): string => \is_string($value) ? $value : throw new \UnexpectedValueException('A push said no text.');
        $count = $data['count'] ?? null;

        return [$push['channel'], $text($data['kind'] ?? null), null === ($data['id'] ?? null) ? null : $text($data['id']), $text($data['action'] ?? null), \is_int($count) ? $count : null];
    }

    /**
     * How the commit folded what was staged before folding moved into staging: every distinct change kept, then each
     * kind and action of more than ten said once with its count, at its first change's place, a deletion never folded.
     *
     * @param list<LiveChange> $sequence
     *
     * @return array{list<array{string, string, ?string, string, ?int}>, list<array<string, mixed>>}
     */
    private static function foldedAtTheCommit(array $sequence): array
    {
        $group = static fn (LiveChange $c): string => implode('|', [$c->companyId?->toRfc4122(), $c->actorUserId?->toRfc4122(), $c->kind, $c->action]);
        $staged = [];
        foreach ($sequence as $change) {
            $staged[$group($change).'|'.$change->id?->toRfc4122()] ??= $change;
        }
        $counts = [];
        foreach ($staged as $change) {
            $counts[$group($change)] = ($counts[$group($change)] ?? 0) + 1;
        }
        $pushes = [];
        $said = [];
        $done = [];
        foreach ($staged as $change) {
            $count = $counts[$group($change)] <= 10 || str_ends_with($change->action, '.deleted') ? null : $counts[$group($change)];
            if (null !== $count && isset($done[$group($change)])) {
                continue;
            }
            $done[$group($change)] = true;
            $id = null === $count ? $change->id?->toRfc4122() : null;
            $pushes[] = ['company:'.$change->companyId?->toRfc4122(), $change->kind, $id, $change->action, $count];
            $said[] = ['kind' => $change->kind, 'id' => $id, 'action' => $change->action, ...(null === $count ? [] : ['bulk' => true, 'count' => $count])];
        }

        return [$pushes, $said];
    }

    public function testResetBetweenRequestsForgetsWhatAnAbandonedUnitStaged(): void
    {
        $this->changes->begin();
        $this->changes->stage(new LiveChange('customer', Uuid::v7(), 'customer.created', null, $this->company));
        $this->changes->reset();
        $this->changes->begin();
        $this->changes->commit();

        self::assertSame([], $this->publisher->pushed);
    }
}
