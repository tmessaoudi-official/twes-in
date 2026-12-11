<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\ImportExport\Application\Export\ExportQuery;
use App\Module\AccountingExport\Application\JournalPeriod;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Domain\Service\WrittenDay;

/**
 * The period a file asks for, `from` and `to`, each a day written YYYY-MM-DD; both are required, and no more days apart
 * than the operator lets one file cover (`$longestDays`, both ends included), refused with that number.
 */
final class PeriodAsked
{
    /** @throws InvalidFilter */
    public static function of(ExportQuery $query, int $longestDays): JournalPeriod
    {
        $period = new JournalPeriod(self::day($query, 'from'), self::day($query, 'to'));
        if ((int) $period->from->diff($period->to)->days >= $longestDays) {
            throw new InvalidFilter('to', \sprintf('A file covers %d days at most.', $longestDays), 'period_longest', ['days' => $longestDays]);
        }

        return $period;
    }

    /**
     * The same period, as the file is named after it.
     *
     * @throws InvalidFilter
     */
    public static function file(ExportQuery $query, int $longestDays): FilePeriod
    {
        $period = self::of($query, $longestDays);

        return new FilePeriod($period->from, $period->to);
    }

    private static function day(ExportQuery $query, string $key): \DateTimeImmutable
    {
        $written = $query->text($key) ?? throw new InvalidFilter($key, 'The period names its first and last day.');
        $day = WrittenDay::parsed($written, zone: new \DateTimeZone('UTC'));
        if (null === $day) {
            throw new InvalidFilter($key, 'A day is written YYYY-MM-DD.');
        }

        return $day;
    }
}
