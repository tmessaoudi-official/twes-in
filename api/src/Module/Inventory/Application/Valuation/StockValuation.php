<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Valuation;

/** What the stock is worth: its total, whether any of it is an estimate, and each product's line by reference. */
final readonly class StockValuation
{
    /** @param list<StockValuationLine> $lines */
    public function __construct(
        public string $total,
        public bool $estimated,
        public array $lines,
    ) {
    }
}
