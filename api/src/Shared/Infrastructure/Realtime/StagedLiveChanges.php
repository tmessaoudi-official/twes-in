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
 * company. The levels are kept here rather
 * than read from the connection, whose transaction the test bundle keeps open around every test, and a unit inside
 * another that rolls back takes back only what it changed (`StagedLevel`). The tab that made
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

    /** @var list<StagedLevel> what each open level staged, the innermost last */
    private array $levels = [];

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
        if ([] !== $this->levels) {
            $this->levels[\count($this->levels) - 1]->stage($change);
        }
    }

    public function begin(): void
    {
        $this->levels[] = new StagedLevel();
    }

    public function commit(): void
    {
        $level = array_pop($this->levels);
        if (null === $level) {
            return;
        }
        if ([] !== $this->levels) {
            $this->levels[\count($this->levels) - 1]->take($level);

            return;
        }
        $names = [];
        $onThePlatform = [];
        foreach ($level->said() as [$change, $count]) {
            $this->publish($change, $names, $onThePlatform, $count);
        }
    }

    public function rollBack(): void
    {
        // What an earlier unit of the same request committed and said stays said.
        array_pop($this->levels);
    }

    public function reset(): void
    {
        $this->levels = [];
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

    /**
     * @param array<string, ?string> $names         the actors' names read so far in this commit
     * @param array<string, true>    $onThePlatform what this commit said on the platform's channel so far: a change said
     *                                              to each member of a company, or to each company of a person, is one there
     * @param ?int                   $count         how many records a bulk change stands for, null for one record
     */
    private function publish(LiveChange $change, array &$names, array &$onThePlatform, ?int $count = null): void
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
            $once = implode('|', [$change->kind, $said['id'], $change->action]);
            if (null !== $count || !isset($onThePlatform[$once])) {
                $this->publisher->push(RealtimeTokens::PLATFORM, ['type' => 'changed', ...$said, 'actor' => null, 'origin' => null]);
            }
            $onThePlatform[$once] = true;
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
