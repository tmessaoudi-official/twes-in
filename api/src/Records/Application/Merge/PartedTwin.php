<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use App\Records\Application\RecordReference;
use Symfony\Component\Uid\Uuid;

/** A row a merge dropped as a twin, whose twin the undo of another merge takes back, with the rank that one held if its rows have one. */
final readonly class PartedTwin
{
    public function __construct(public RecordReference $reference, public Uuid $copyId, public Uuid $mergeId, public Uuid $keptId, public ?string $rank = null)
    {
    }
}
