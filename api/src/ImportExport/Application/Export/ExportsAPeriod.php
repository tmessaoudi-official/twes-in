<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Shared\Domain\Exception\InvalidFilter;

/**
 * A file that is always asked for a period, as an accountant's journal is: its name says the period, as a report's
 * does, rather than the list's name alone. A list whose day filter is one filter among others is not one.
 */
interface ExportsAPeriod extends DeclaresExport
{
    /** @throws InvalidFilter when the period asked is not one the file is made for */
    public function period(ExportQuery $query): FilePeriod;
}
