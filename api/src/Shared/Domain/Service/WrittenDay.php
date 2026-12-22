<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Service;

/**
 * A day, or a moment, written in a known format: `createFromFormat('!Y-m-d', '2026-13-45')` does not fail, it rolls into
 * the next year and answers a date, so what was typed, sent or imported is one only once it reads back as written. The
 * one place that parses such a text: `scripts/gates/day-parsing.sh` refuses `createFromFormat` anywhere else in `api/src`
 * unless its line says why.
 */
final class WrittenDay
{
    /**
     * The day written, at the start of its first unit not in the format (midnight for a day), in the zone given or the
     * default one; null when the text is not that format or names a day or a time the calendar lacks. A NUL byte, which
     * a request may send and no written day holds, makes PHP throw rather than answer false, so it is looked for first.
     * PHP writes a year 0 back as it was written and the database has none, so a day in it is none; nor is the first day
     * of year 1, whose midnight east of Greenwich is still in year 0 once kept in UTC.
     */
    public static function parsed(string $written, string $format = 'Y-m-d', ?\DateTimeZone $zone = null): ?\DateTimeImmutable
    {
        if (str_contains($written, "\0")) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!'.$format, $written, $zone);

        return false === $day || $day->format($format) !== $written || (int) $day->modify('-1 day')->format('Y') < 1 ? null : $day;
    }
}
