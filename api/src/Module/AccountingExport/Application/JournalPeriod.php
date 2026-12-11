<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Application;

use App\Shared\Domain\Exception\InvalidFilter;

/**
 * The days an accountant's file covers, both included, in order. How many days one file covers is the operator's
 * (app.accounting_export.longest_days), said where the period is asked (`PeriodAsked`).
 */
final readonly class JournalPeriod
{
    /** @throws InvalidFilter */
    public function __construct(public \DateTimeImmutable $from, public \DateTimeImmutable $to)
    {
        if ($from > $to) {
            throw new InvalidFilter('from', 'The period starts on or before the day it ends.');
        }
    }
}
