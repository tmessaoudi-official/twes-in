<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use App\Records\Application\RecordReference;
use Symfony\Component\Uid\Uuid;

/**
 * The rows that only link two records, each of a subject that is merged, as a product's vendor does. Merges of the two
 * subjects cross on them: what one moves the other may move again, or drop as a twin of a row that a third had moved, so
 * undoing one is not taking back its own moves alone.
 */
interface CrossedRows
{
    /**
     * Before a merge is undone, puts the rows where the other merges, those still to be undone, would have put them had
     * it never been made, each noted under the merges that move it or copied under the one that drops it. Its undo then
     * finds only what no longer stands: a row in the bin, or one a person took away since, which stays away.
     *
     * @return int how many of the rows it had dropped stand again under a record the others merged since
     */
    public function replayWithout(Uuid $companyId, Uuid $undoneId, RecordReference $one, RecordReference $other): int;
}
