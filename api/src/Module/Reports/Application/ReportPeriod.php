<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Application;

/**
 * The calendar days a report reads, both ends included, in the company's own calendar. A plain value, as a port carries:
 * how many days one question may read is the operator's (app.reports.longest_days), said where the period is asked
 * (ReportRequest), since a comparison is a period this one derives.
 */
final readonly class ReportPeriod
{
    public \DateTimeImmutable $from;
    public \DateTimeImmutable $to;

    public function __construct(\DateTimeImmutable $from, \DateTimeImmutable $to)
    {
        $this->from = $from->setTime(0, 0);
        $this->to = $to->setTime(0, 0);
        if ($this->to < $this->from) {
            throw new InvalidReportRequest('The period ends before it starts.', 'to', 'on_or_after', ['day' => $this->from->format('Y-m-d')]);
        }
    }
}
