<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\ShortSales;

/**
 * A line of a product whose stock is kept, counted in another unit than that stock: no unit converts into another, so
 * the line can move no stock. Named by its index on the document, its product, and the unit the stock is counted in.
 */
final readonly class LineInAnotherUnit
{
    public function __construct(
        public int $index,
        public string $productReference,
        public string $productName,
        public string $stockUnit,
    ) {
    }

    /** @return array{product: string, name: string, unit: string} what the refusal names */
    public function params(): array
    {
        return ['product' => $this->productReference, 'name' => $this->productName, 'unit' => $this->stockUnit];
    }
}
