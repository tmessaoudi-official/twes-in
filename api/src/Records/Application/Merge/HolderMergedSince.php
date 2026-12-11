<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

/**
 * A restore whose records belong to one merged into another since: put back under it, they would stand under a record
 * kept only as an alias, and undoing that merge would not follow them. The merge is undone first, or the records stay.
 */
final class HolderMergedSince extends \RuntimeException
{
    public function __construct(public readonly string $table)
    {
        parent::__construct(\sprintf('What the restore puts back belongs to a %s merged into another since.', $table));
    }
}
