<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;
use Symfony\Component\Uid\Uuid;

/**
 * The rows a delete, an import's undo or an erasure copied before taking them, which no merge reads: what a merge made
 * meanwhile would have moved is still under the record merged away there.
 */
interface CopiedRows
{
    /**
     * The records the copies name through the reference, on the rows a merge would move.
     *
     * @return list<Uuid>
     */
    public function namedBy(Uuid $companyId, Uuid $takenBy, RecordReference $reference): array;

    /**
     * What the record was merged into, one merge at a time, and that merge while it can still be undone; null when it
     * stands as itself. Held until the transaction ends, so that a merge or its undo running meanwhile is waited for.
     */
    public function mergedInto(Uuid $companyId, RecordSubject $subject, Uuid $id): ?FollowedMerge;

    /**
     * Points the copies naming the record at the one it was merged into, as the merge did the rows that stood: a twin is
     * dropped, each row and its document another version, and all of it noted under the merge while it can be undone.
     *
     * @return int how many records moved, a document counted once whatever its lines
     */
    public function follow(Uuid $companyId, Uuid $takenBy, RecordReference $reference, Uuid $id, FollowedMerge $merge): int;
}
