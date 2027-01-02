<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Valuation;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Domain\ValueObject\StockValue;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * What the stock is worth, line by line and in total, one reading for the screen and for its file: each product at the
 * weighted average of what came in, stock whose cost is not known counted apart and adding nothing, so the total is
 * never a guess. Whoever calls it has already checked that the reader may read both the stock and what it cost.
 */
final readonly class ValueStock
{
    public function __construct(private KeepStock $stock, private ProductRepository $products)
    {
    }

    public function handle(Company $company): StockValuation
    {
        $values = $this->stock->valuation($company);
        $products = [];
        foreach ($this->products->ofIdsInCompany(\array_map(static fn (StockValue $value): Uuid => $value->productId, $values), $company->getId()) as $product) {
            $products[$product->getId()->toRfc4122()] = $product;
        }

        $total = new Number('0.000');
        $lines = [];
        $estimated = false;
        foreach ($values as $value) {
            $product = $products[$value->productId->toRfc4122()] ?? null;
            $amount = new Number($value->value)->round(3);
            $total = $total->add($amount);
            $valued = new Number($value->quantity)->sub($value->unvaluedQuantity);
            $lines[] = new StockValuationLine(
                productId: $value->productId->toRfc4122(),
                productReference: $product?->getReference() ?? '',
                productName: $product?->getDetails()->name ?? '',
                unitCode: $product?->getUnit()->getCode() ?? '',
                unitName: $product?->getUnit()->getName() ?? '',
                quantity: $value->quantity,
                unitCost: 1 === $valued->compare(0) ? new Number($value->value)->div($valued, 10)->round(4)->value : null,
                value: $amount->value,
                unvaluedQuantity: $value->unvaluedQuantity,
                estimatedQuantity: $value->estimatedQuantity,
            );
            $estimated = $estimated || 0 !== new Number($value->estimatedQuantity)->compare(0);
        }
        usort($lines, static fn (StockValuationLine $a, StockValuationLine $b): int => strcmp($a->productReference, $b->productReference));

        return new StockValuation($total->value, $estimated, $lines);
    }
}
