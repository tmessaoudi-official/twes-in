<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasureReference;

/**
 * An order to a vendor, a draft as well as a sent one, is no part's to erase: what it names is switched off instead.
 */
final readonly class PurchaseErasureReferences implements DeclaresErasure
{
    public function steps(): array
    {
        return [];
    }

    public function references(): array
    {
        return [
            ErasureReference::archive('purchase_order', 'vendor_id', 'vendor', 'An order names the vendor it is placed with.'),
            ErasureReference::ignore('goods_receipt_line', 'location_id', 'product_home_location', 'Goods are received at a place of the stock, never at a product\'s usual place.'),
            ErasureReference::archive('purchase_order_line', 'product_id', 'product', 'An order line names the product ordered.'),
        ];
    }

    public function files(): array
    {
        return [];
    }
}
