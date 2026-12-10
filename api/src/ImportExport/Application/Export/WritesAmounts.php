<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * A file that writes money: it names the columns holding an amount, each written through `FileAmounts` at its
 * currency's decimals, so a column of euros reads 12.50 in every file whatever the database kept.
 */
interface WritesAmounts extends DeclaresExport
{
    /** @return list<string> the columns, among `columns()`, that hold an amount */
    public function amountColumns(): array;
}
