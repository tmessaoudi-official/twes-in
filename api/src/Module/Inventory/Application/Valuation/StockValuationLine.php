<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Valuation;

/**
 * One product's stock and what it is worth. The quantities are the stock's decimals; the unit cost is the weighted
 * average over what has a known cost, null when none has; the value is at three decimals, what the total adds.
 */
final readonly class StockValuationLine
{
    public function __construct(
        public string $productId,
        public string $productReference,
        public string $productName,
        public string $unitCode,
        public string $unitName,
        public string $quantity,
        public ?string $unitCost,
        public string $value,
        public string $unvaluedQuantity,
        public string $estimatedQuantity,
    ) {
    }
}
