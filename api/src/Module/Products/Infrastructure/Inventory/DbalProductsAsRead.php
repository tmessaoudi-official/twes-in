<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Inventory;

use App\Module\Inventory\Application\ProductsAsRead;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Answers the inventory's `ProductsAsRead` port, from the rows as they stand and in the order every other holder takes. */
final readonly class DbalProductsAsRead implements ProductsAsRead
{
    public function __construct(private Connection $connection)
    {
    }

    public function firstChanged(array $products): ?Product
    {
        $kept = $this->connection->fetchAllAssociativeIndexed(
            'SELECT id, unit_id, kind, tracking FROM product WHERE id IN (:ids) ORDER BY id FOR KEY SHARE',
            ['ids' => array_keys($products)],
            ['ids' => ArrayParameterType::STRING],
        );
        foreach ($products as $id => $product) {
            $now = $kept[$id] ?? null;
            if (null === $now || $now['unit_id'] !== $product->getUnit()->getId()->toRfc4122() || (ProductKind::Goods->value === $now['kind']) !== $product->isGoods() || $now['tracking'] !== $product->getTracking()->value) {
                return $product;
            }
        }

        return null;
    }
}
