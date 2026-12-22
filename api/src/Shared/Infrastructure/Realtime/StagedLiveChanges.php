<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Realtime;

use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Application\RealtimeTokens;
use App\Shared\Infrastructure\Doctrine\StagedUntilCommit;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds what a unit of work changed until DoctrineTransactions commits its outermost level, then pushes each change
 * once to the company's channel, to the person's own when it is theirs, or to the actor's own when it belongs to no
 * company. The depth is counted here rather
 * than read from the connection, whose transaction the test bundle keeps open around every test. The tab that made
 * the request names itself in an `X-Tab` header, echoed as `origin`, so it can tell its own change from another's.
 * Past ten changes of one kind and action by one person, as a file's import makes, they are said once as a bulk change
 * naming how many, so a screen reads its list again once, and only the first of them is kept beside the records' ids
 * from the eleventh on, as a file of thousands of rows is one unit; a deletion is always said record by record, since an open
 * editor must hear that its own record is gone. The tab itself never hears its echo through the connection, so what a
 * request from a tab said is kept for its answer (`LiveChangesAnswer`), and its own screens hear it there. The kinds
 * /platform shows (`app.realtime.platform_kinds`) are said on the platform's channel too, to operators who work in no
 * company, by kind, record and action alone, when they are a company's or an account's: who did it, and every other
 * kind, stay the company's, and one said to its actor alone stays theirs. A change said to everyone goes to the
 * installation's channel alone, which every person's token carries, operators' included, so it is not said again on the
 * platform's.
 */
final class StagedLiveChanges implements LiveChanges, StagedUntilCommit, ResetInterface
{
    private const string TAB = '/^[A-Za-z0-9-]{1,64}$/D';

    private const int ONE_BY_ONE = 10;

    private int $depth = 0;

    /** @var array<string, LiveChange> */
    private array $staged = [];

    /** @var array<string, list<string>> the keys staged of each group not folded yet, deletions aside */
    private array $members = [];

    /** @var array<string, array{count: int, seen: array<string, true>}> each folded group's count and the ids it holds */
    private array $folded = [];

    /** @var list<array{kind: string, id: ?string, action: string, bulk?: true, count?: int}> */
    private array $said = [];

    /** @param list<string> $platformKinds */
    public function __construct(
        private readonly RealtimePublisher $publisher,
        private readonly UserRepository $users,
        private readonly RequestStack $requests,
        #[Autowire(param: 'app.realtime.platform_kinds')]
        private readonly array $platformKinds,
    ) {
    }

    public function stage(LiveChange $change): void
    {
        if (0 === $this->depth) {
            return;
        }
        $group = $this->groupOf($change);
        if (isset($this->folded[$group])) {
            $id = $change->id?->toBinary() ?? '';
            if (!isset($this->folded[$group]['seen'][$id])) {
                $this->folded[$group]['seen'][$id] = true;
                ++$this->folded[$group]['count'];
            }

            return;
        }
        $key = $group.'|'.$change->id?->toRfc4122();
        if (isset($this->staged[$key])) {
            return;
        }
        $this->staged[$key] = $change;
        if (str_ends_with($change->action, '.deleted')) {
            return;
        }
        $this->members[$group][] = $key;
        if (\count($this->members[$group]) > self::ONE_BY_ONE) {
            $this->fold($group);
        }
    }

    public function begin(): void
    {
        ++$this->depth;
    }

    public function commit(): void
    {
        if (--$this->depth > 0) {
            return;
        }
        $this->depth = 0;
        $staged = $this->staged;
        $folded = $this->folded;
        $this->forget();
        $names = [];
        foreach ($staged as $change) {
            // A folded group keeps only its first change, said where it was first staged with how many it stands for.
            $this->publish($change, $names, $folded[$this->groupOf($change)]['count'] ?? null);
        }
    }

    public function rollBack(): void
    {
        // What an earlier unit of the same request committed and said stays said.
        if (--$this->depth <= 0) {
            $this->depth = 0;
            $this->forget();
        }
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->forget();
        $this->said = [];
    }

    /**
     * What this request said, for the tab that made it, in the order it was said; nothing for a request naming no tab.
     *
     * @return list<array{kind: string, id: ?string, action: string, bulk?: true, count?: int}>
     */
    public function saidHere(): array
    {
        return $this->said;
    }

    /** Keeps a group's first change and the ids of all of them: its other changes would be said as its count only. */
    private function fold(string $group): void
    {
        $keys = $this->members[$group];
        unset($this->members[$group]);
        $seen = [];
        foreach ($keys as $at => $key) {
            $seen[$this->staged[$key]->id?->toBinary() ?? ''] = true;
            if (0 !== $at) {
                unset($this->staged[$key]);
            }
        }
        $this->folded[$group] = ['count' => \count($keys), 'seen' => $seen];
    }

    private function forget(): void
    {
        $this->staged = [];
        $this->members = [];
        $this->folded = [];
    }

    private function groupOf(LiveChange $change): string
    {
        return implode('|', [$change->toEveryone ? 'everyone' : '', $change->companyId?->toRfc4122(), $change->forUserId?->toRfc4122(), $change->actorUserId?->toRfc4122(), $change->kind, $change->action]);
    }

    /**
     * @param array<string, ?string> $names the actors' names read so far in this commit
     * @param ?int                   $count how many records a bulk change stands for, null for one record
     */
    private function publish(LiveChange $change, array &$names, ?int $count = null): void
    {
        $channel = match (true) {
            $change->toEveryone => RealtimeTokens::INSTALLATION,
            null !== $change->companyId => 'company:'.$change->companyId->toRfc4122(),
            null !== $change->forUserId => 'user:'.$change->forUserId->toRfc4122(),
            null !== $change->actorUserId => 'user:'.$change->actorUserId->toRfc4122(),
            default => null,
        };
        if (null === $channel) {
            return;
        }
        $said = [
            'kind' => $change->kind,
            'id' => null === $count ? $change->id?->toRfc4122() : null,
            'action' => $change->action,
            ...(null === $count ? [] : ['bulk' => true, 'count' => $count]),
        ];
        $origin = $this->origin();
        if ((null !== $change->companyId || null !== $change->forUserId) && \in_array($change->kind, $this->platformKinds, true)) {
            $this->publisher->push(RealtimeTokens::PLATFORM, ['type' => 'changed', ...$said, 'actor' => null, 'origin' => null]);
        }
        $this->publisher->push($channel, [
            'type' => 'changed',
            'kind' => $said['kind'],
            'id' => $said['id'],
            'action' => $said['action'],
            'actor' => null === $change->actorUserId ? null : [
                'id' => $change->actorUserId->toRfc4122(),
                'name' => $this->nameOf($change->actorUserId, $names),
            ],
            'origin' => $origin,
            ...(null === $count ? [] : ['bulk' => true, 'count' => $count]),
        ]);
        // What is said to a person about what is theirs is for their other screens: the tab that asked already knows.
        if (null !== $origin && null === $change->forUserId) {
            $this->said[] = $said;
        }
    }

    /** @param array<string, ?string> $names */
    private function nameOf(Uuid $actor, array &$names): ?string
    {
        $key = $actor->toRfc4122();
        if (!\array_key_exists($key, $names)) {
            $names[$key] = $this->users->ofId($actor)?->getDisplayName();
        }

        return $names[$key];
    }

    private function origin(): ?string
    {
        $tab = $this->requests->getCurrentRequest()?->headers->get('X-Tab');

        return null !== $tab && 1 === preg_match(self::TAB, $tab) ? $tab : null;
    }
}
