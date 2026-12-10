<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

/** A format that could print a number another series of the same document type prints, refused when it is written. */
final class NumberingSeriesOverlap extends \RuntimeException
{
    /** The establishment whose series could print the same numbers, and that series' format, which the refusal names. */
    public function __construct(
        public readonly string $establishment,
        public readonly string $otherFormat,
        string $message,
    ) {
        parent::__construct($message);
    }
}
