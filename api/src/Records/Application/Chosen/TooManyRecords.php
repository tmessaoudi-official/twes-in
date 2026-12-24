<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Chosen;

/** More records named than one act on a selection takes (`ListLimits::SELECTION`). */
final class TooManyRecords extends \RuntimeException
{
    public function __construct(public readonly int $most)
    {
        parent::__construct(\sprintf('One act takes at most %d records.', $most));
    }
}
