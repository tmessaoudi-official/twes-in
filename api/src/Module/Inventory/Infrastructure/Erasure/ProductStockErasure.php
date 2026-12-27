<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;

/**
 * What the stock keeps of a product: its usual places and reorder points go with it, its movements and lots keep it,
 * switched off, since what the stock did is never erased.
 */
final readonly class ProductStockErasure implements DeclaresErasure
{
    public function steps(): array
    {
        return [
            ErasedRows::under('products', 'product', 'product_home_location', 'product_id'),
            ErasedRows::under('products', 'product', 'product_reorder_point', 'product_id'),
        ];
    }

    public function references(): array
    {
        return [
            ErasureReference::archive('stock_movement', 'product_id', 'product', 'A movement names the product it moved.'),
            ErasureReference::archive('stock_movement', 'vendor_id', 'vendor', 'Goods received name the vendor they came from.'),
            ErasureReference::archive('stock_lot', 'product_id', 'product', 'A lot names the product it is of.'),
        ];
    }

    public function files(): array
    {
        return [];
    }
}
