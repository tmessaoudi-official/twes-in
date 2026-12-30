<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\ValueObject;

/** When a series' sequence starts again at one: on the first number of a new year, of a new month, or never. */
enum ResetPeriod: string
{
    case Yearly = 'yearly';
    case Monthly = 'monthly';
    case Never = 'never';

    /**
     * Whether a sequence whose last number was given in one month starts again by another; each a year, then a month.
     *
     * @param array{int, int} $last
     * @param array{int, int} $period
     */
    public function startsAgain(array $last, array $period): bool
    {
        return match ($this) {
            self::Yearly => $period[0] > $last[0],
            self::Monthly => $period > $last,
            self::Never => false,
        };
    }
}
