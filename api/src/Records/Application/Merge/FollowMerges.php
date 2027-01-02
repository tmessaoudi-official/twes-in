<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use Symfony\Component\Uid\Uuid;

/**
 * Before what a delete, an import's undo or an erasure took is put back, points it at the records kept by the merges
 * made since: a draft deleted while its customer still stood comes back for the customer it was merged into, as every
 * draft that stood was moved, never naming a record no list shows. Undoing the merge takes it back with the others.
 * What a merge leaves with the record merged away (a sent document, a credit note) comes back naming it, as it does there.
 */
final readonly class FollowMerges
{
    /** What was put back under the record another was merged into, one table each, with how many. */
    public const string FOLLOWED = 'records.followed_merge';

    public function __construct(private RecordCatalogue $catalogue, private CopiedRows $copies, private CrossedRows $crossed, private Effects $effects)
    {
    }

    /** @param list<Uuid> $restored the records being put back themselves, which their own merge no longer holds */
    public function handle(Uuid $companyId, Uuid $takenBy, array $restored = []): void
    {
        $own = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $restored);
        $followed = [];
        foreach ($this->catalogue->references() as $reference) {
            if (!$this->moves($reference)) {
                continue;
            }
            foreach ($this->copies->namedBy($companyId, $takenBy, $reference) as $id) {
                if (\in_array($id->toRfc4122(), $own, true)) {
                    continue;
                }
                $moved = $this->followed($companyId, $takenBy, $reference, $id);
                if ($moved > 0) {
                    $table = $reference->parentTable ?? $reference->table;
                    $followed[$table] = ($followed[$table] ?? 0) + $moved;
                }
            }
        }
        foreach ($followed as $table => $count) {
            $this->effects->said(new Effect(self::FOLLOWED, $takenBy, ['table' => $table, 'count' => $count]));
        }
    }

    /**
     * Before a merge is undone, the rows that merges of its subject and of another both move are put as the others alone
     * would have them: what those rows say of either record depends on every merge still standing, not on one.
     */
    public function replayWithout(Uuid $companyId, Uuid $undoneId, string $subject): void
    {
        foreach ($this->catalogue->naming($subject) as $reference) {
            $other = $this->crossing($reference);
            $followed = null === $other ? 0 : $this->crossed->replayWithout($companyId, $undoneId, $reference, $other);
            if ($followed > 0) {
                $this->effects->said(new Effect(self::FOLLOWED, $undoneId, ['table' => $reference->table, 'count' => $followed]));
            }
        }
    }

    /**
     * Before a merge is undone, the rows other merges dropped as twins of those it takes back; `standApart` puts them
     * back once it has, or the records those merges kept would lose what the rows said.
     *
     * @return list<PartedTwin>
     */
    public function parting(Uuid $companyId, Uuid $undoneId): array
    {
        $parting = [];
        foreach ($this->catalogue->references() as $reference) {
            if ([] !== $reference->twinColumns && $this->moves($reference) && null === $this->crossing($reference)) {
                $parting = [...$parting, ...$this->copies->parting($companyId, $undoneId, $reference)];
            }
        }

        return $parting;
    }

    /** @param list<PartedTwin> $parting */
    public function standApart(Uuid $companyId, array $parting): void
    {
        foreach ($parting as $parted) {
            $this->copies->standApart($companyId, $parted);
        }
    }

    /** One merge after the other, so that each one's undo finds what it moved: how many followed the first. */
    private function followed(Uuid $companyId, Uuid $takenBy, RecordReference $reference, Uuid $id): int
    {
        $subject = $this->catalogue->subject((string) $reference->subject);
        $moved = 0;
        $seen = [];
        while (!isset($seen[$id->toRfc4122()]) && null !== $merge = $this->copies->mergedInto($companyId, $subject, $id)) {
            $seen[$id->toRfc4122()] = true;
            $moved = max($moved, $this->copies->follow($companyId, $takenBy, $reference, $id, $merge));
            $id = $merge->keptId;
        }

        return $moved;
    }

    /** The other link of a row that is a twin by it, where merges move it too. */
    private function crossing(RecordReference $reference): ?RecordReference
    {
        return $this->moves($reference)
            ? array_find($this->catalogue->references(), fn (RecordReference $other): bool => $other->table === $reference->table && \in_array($other->column, $reference->twinColumns, true) && $this->moves($other))
            : null;
    }

    private function moves(RecordReference $reference): bool
    {
        return null !== $reference->subject
            && null !== $this->catalogue->subject($reference->subject)->mergedAway
            // What names a row of the record follows that row, wherever it goes.
            && null === $reference->belowTable
            && \in_array($reference->onMerge, [RecordMerge::Moves, RecordMerge::MovesOrDrops], true);
    }
}
