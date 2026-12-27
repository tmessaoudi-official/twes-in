<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;

/**
 * The price lists go with « Produits et tarifs », and those made for one customer with that customer: emptied of its
 * customer, such a list would become everybody's.
 */
final readonly class PriceListsErasure implements DeclaresErasure
{
    public function steps(): array
    {
        $lists = ErasedRows::of('products', 'price_list', 'true', 'price_lists', 'price_list');
        $ofCustomers = ErasedRows::under('customers', 'customer', 'price_list', 'customer_id', counted: 'price_lists', live: 'price_list');

        return [
            $lists,
            $lists->child('price_list_item', 'price_list_id'),
            $ofCustomers,
            $ofCustomers->child('price_list_item', 'price_list_id'),
        ];
    }

    public function references(): array
    {
        return [ErasureReference::ignore('price_list_item', 'product_id', 'product', 'Every price list goes with the products, its prices with it.')];
    }

    public function files(): array
    {
        return [];
    }
}
