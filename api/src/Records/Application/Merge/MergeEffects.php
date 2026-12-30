<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * What a merge of one subject does beyond pointing rows elsewhere, said by the module that owns it in its own
 * `Infrastructure/Records/`: a product's stock, which no row moves, is carried across by movements of its own. Both run
 * inside the merge's, or the undo's, transaction, so a refusal leaves nothing done.
 */
#[AutoconfigureTag('app.record.merge_effects')]
interface MergeEffects
{
    /** The subject whose merges this answers. */
    public function subject(): string;

    /**
     * What merging these records would do beyond pointing rows elsewhere, said of each before anything runs and true
     * whichever of them is kept, read only: a kind the screens word and its figures, only those the actor may read.
     *
     * @param non-empty-list<Uuid> $ids
     *
     * @return array<string, list<array{kind: string, params: array<string, string|int>}>> by record id, a record carrying nothing left out
     */
    public function previewing(Uuid $companyId, array $ids, MergeActor $actor): array;

    /**
     * Why this merge would be refused, asked before the proof is, read only and without a lock: a person is never asked
     * to prove who they are for a merge refused anyway. `merging` asks again under the merge's locks, which decide; a
     * record the company does not hold is left to the merge, which refuses it as unknown.
     *
     * @param non-empty-list<Uuid> $mergedIds
     *
     * @throws MergeRefused
     */
    public function refusing(Uuid $companyId, Uuid $keptId, array $mergedIds, MergeActor $actor): void;

    /**
     * Before the merge, or its undo, locks the records themselves: holds what the module's other writers hold before
     * they reach those records, in their order, so neither side holds what the other waits for. Refuses nothing and
     * reads no record, whose rows are not locked yet.
     *
     * @param non-empty-list<Uuid> $mergedIds
     */
    public function holding(Uuid $companyId, Uuid $keptId, array $mergedIds): void;

    /**
     * Before the records merged away are aliased, while they still stand as themselves; what the merge writes beyond
     * merging, the actor must hold the right to.
     *
     * @param non-empty-list<Uuid> $mergedIds
     *
     * @throws MergeRefused
     */
    public function merging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, MergeActor $actor, \DateTimeImmutable $at): void;

    /**
     * Before anything the merge moved or noted goes back: what was done since that would stand in its way steps aside.
     */
    public function beforeUnmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId): void;

    /**
     * Once every link is pointed back, so the records merged away stand as themselves again.
     *
     * @param non-empty-list<Uuid> $mergedIds
     *
     * @throws MergeRefused
     */
    public function unmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, ?Uuid $actorUserId, \DateTimeImmutable $at): void;
}
