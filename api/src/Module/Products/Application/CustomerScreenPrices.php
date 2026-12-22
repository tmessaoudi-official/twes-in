<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Module\Products\Domain\Model\Product;

/**
 * The net price one piece of a product is sold at to nobody in particular, which the customer screen shows no price
 * under. A port this module owns, answered by the price lists', so neither calls into the other.
 */
interface CustomerScreenPrices
{
    /** @return string the price, net of tax, as a list row or the product keeps it */
    public function startingPrice(Product $product): string;
}
