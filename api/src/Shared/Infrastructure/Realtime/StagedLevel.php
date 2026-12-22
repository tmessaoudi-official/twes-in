<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Realtime;

use App\Shared\Application\LiveChange;
use Symfony\Component\Uid\Uuid;

/**
 * What one unit of work staged for `StagedLiveChanges`: each change once, in the order it was first said, and a kind and
 * action past ten by one person as its first change and the ids of all of them, a deletion never folded. A unit inside
 * another keeps a level of its own: committed, it is laid over the outer one as if that one had staged it all; rolled
 * back, it is dropped, and the outer one never knew of it.
 */
final class StagedLevel
{
    private const int ONE_BY_ONE = 10;

    /** @var array<string, LiveChange> */
    private array $staged = [];

    /** @var array<string, list<string>> the keys staged of each group not folded yet, deletions aside */
    private array $members = [];

    /** @var array<string, array{count: int, seen: array<string, true>}> each folded group's count and the ids it holds */
    private array $folded = [];

    public function stage(LiveChange $change): void
    {
        $group = self::groupOf($change);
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

    /** Stages here what an inner unit staged, once it committed. */
    public function take(self $inner): void
    {
        foreach ($inner->staged as $change) {
            $folded = $inner->folded[self::groupOf($change)] ?? null;
            if (null === $folded) {
                $this->stage($change);

                continue;
            }
            foreach (array_keys($folded['seen']) as $id) {
                $this->stage(new LiveChange($change->kind, '' === $id ? null : Uuid::fromBinary($id), $change->action, $change->actorUserId, $change->companyId, $change->forUserId, $change->toEveryone));
            }
        }
    }

    /** @return iterable<array{LiveChange, ?int}> each change to say, with how many a bulk one stands for */
    public function said(): iterable
    {
        foreach ($this->staged as $change) {
            // A folded group keeps only its first change, said where it was first staged with how many it stands for.
            yield [$change, $this->folded[self::groupOf($change)]['count'] ?? null];
        }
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

    private static function groupOf(LiveChange $change): string
    {
        return implode('|', [$change->toEveryone ? 'everyone' : '', $change->companyId?->toRfc4122(), $change->forUserId?->toRfc4122(), $change->actorUserId?->toRfc4122(), $change->kind, $change->action]);
    }
}
