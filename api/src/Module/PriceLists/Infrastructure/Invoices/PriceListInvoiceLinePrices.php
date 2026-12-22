<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Infrastructure\Invoices;

use App\Module\Invoices\Application\InvoiceLinePrices;
use App\Module\PriceLists\Infrastructure\StartingPrices;
use App\Module\Products\Domain\Model\Product;
use Symfony\Component\Uid\Uuid;

/** Answers the invoices module's `InvoiceLinePrices` port out of this module. */
final readonly class PriceListInvoiceLinePrices implements InvoiceLinePrices
{
    public function __construct(private StartingPrices $prices)
    {
    }

    public function startingPrice(Product $product, Uuid $customerId, string $quantity): string
    {
        return $this->prices->of($product, $customerId, $quantity);
    }
}
