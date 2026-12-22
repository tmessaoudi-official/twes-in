<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Infrastructure\Products;

use App\Module\PriceLists\Infrastructure\StartingPrices;
use App\Module\Products\Application\CustomerScreenPrices;
use App\Module\Products\Domain\Model\Product;

/** Answers the products module's `CustomerScreenPrices` port out of this module. */
final readonly class PriceListCustomerScreenPrices implements CustomerScreenPrices
{
    public function __construct(private StartingPrices $prices)
    {
    }

    public function startingPrice(Product $product): string
    {
        return $this->prices->of($product, null, '1');
    }
}
