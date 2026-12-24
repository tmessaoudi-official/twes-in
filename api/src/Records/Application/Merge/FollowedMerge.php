<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use Symfony\Component\Uid\Uuid;

/** The record a merge kept, and the merge itself while it can still be undone, null once it is final. */
final readonly class FollowedMerge
{
    public function __construct(public Uuid $keptId, public ?Uuid $mergeId)
    {
    }
}
