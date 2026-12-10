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

/** The period a file asks for, `from` and `to`, each a day written YYYY-MM-DD; both are required. */
final class PeriodAsked
{
    /** @throws InvalidFilter */
    public static function of(ExportQuery $query): JournalPeriod
    {
        return new JournalPeriod(self::day($query, 'from'), self::day($query, 'to'));
    }

    /**
     * The same period, as the file is named after it.
     *
     * @throws InvalidFilter
     */
    public static function file(ExportQuery $query): FilePeriod
    {
        $period = self::of($query);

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
