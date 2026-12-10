<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Inventory;

use App\Module\Inventory\Application\ReceiptCost\ReceiptCosts;
use App\Module\Products\Application\ChangeProductCost;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductCostChangeRepository;
use App\Module\Products\Domain\ValueObject\CostChangeSource;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/** Answers the inventory's `ReceiptCosts` port: a receipt changes the cost as this module changes any cost, with its history. */
final readonly class ProductCostOnReceipt implements ReceiptCosts
{
    public function __construct(private ChangeProductCost $changeCost, private ProductCostChangeRepository $history)
    {
    }

    public function received(Company $company, Product $product, string $cost, Uuid $receiptId, ?Uuid $actorUserId): void
    {
        $this->changeCost->handle($company, $product, $cost, CostChangeSource::Receipt, $receiptId, $actorUserId);
    }

    public function movedBy(Company $company, Product $product, Uuid $receiptId): ?string
    {
        if (!$this->history->changedBy(CostChangeSource::Receipt, $receiptId, $company->getId())) {
            return null;
        }
        $cost = $product->getDetails()->costPrice;
        if (null !== $cost && !is_numeric($cost)) {
            throw new \LogicException('A product cost is a number or nothing.');
        }

        return $cost;
    }
}
