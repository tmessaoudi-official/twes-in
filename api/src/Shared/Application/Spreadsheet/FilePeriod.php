<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Spreadsheet;

/**
 * The days a file was asked for. Every file asked for a period is named after it, one way: a report, an accountant's
 * journal or the tax summary, so one month's file saved beside another's never takes its place, and the folder reads
 * which is which.
 */
final readonly class FilePeriod
{
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
    ) {
    }

    /** `<subject>_<first day>_<last day>.<extension>`, or `<subject>_<day>.<extension>` for a period of one day. */
    public function fileName(string $subject, SpreadsheetFormat $format): string
    {
        $from = $this->from->format('Y-m-d');
        $to = $this->to->format('Y-m-d');
        $days = $from === $to ? $from : $from.'_'.$to;

        return \sprintf('%s_%s.%s', $subject, $days, $format->extension());
    }
}
