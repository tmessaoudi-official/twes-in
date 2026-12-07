<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Domain\ValueObject;

/**
 * From when a country's retention years run for a company closed down, named by its preset (docs/fiscal/<CC>.md § 1a).
 * A start is one no law can run past, so retention is never shorter than the law whichever start applies; a later one,
 * once sourced, is a case here and a line of the preset.
 */
enum RetentionStart: string
{
    /** 31 December of the year it closed: no keeping time of FR's or TN's runs later than the end of its last year. */
    case ClosingYearEnd = 'closing_year_end';

    /**
     * The last day a company closed on a day of its own calendar is kept.
     *
     * @param int $years      the preset's years, the law's
     * @param int $extraYears the years the platform adds, never fewer than none
     */
    public function lastDay(\DateTimeImmutable $closedOn, int $years, int $extraYears): \DateTimeImmutable
    {
        if ($years < 1 || $extraYears < 0) {
            throw new \InvalidArgumentException(\sprintf('A retention of %d years and %d more keeps less than the law.', $years, $extraYears));
        }

        return match ($this) {
            self::ClosingYearEnd => new \DateTimeImmutable(\sprintf('%04d-12-31', (int) $closedOn->format('Y') + $years + $extraYears)),
        };
    }
}
