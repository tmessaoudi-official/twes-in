<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;
use App\Erasure\Application\NamedFile;

/**
 * « Produits et tarifs »: every product nothing names goes with its codes, vendors, photos, costs, places and settings;
 * one a document, an order, a movement or a lot names is switched off, and so stays in what was issued or counted. The
 * categories stay: they are how the shop files its products, not the products. A vendor erased takes the codes and links
 * that are theirs, as a vendor's own code reads nothing without them.
 */
final readonly class ProductsErasure implements DeclaresErasure
{
    public function steps(): array
    {
        $products = ErasedRows::of('products', 'product', 'true', 'products', 'product')->archiving('archived');

        return [
            $products,
            $products->child('product_barcode', 'product_id'),
            $products->child('product_vendor', 'product_id'),
            $products->child('product_photo', 'product_id'),
            $products->child('product_cost_change', 'product_id'),
            $products->childByPath('setting', 'level_id', "level = 'product'"),
            ErasedRows::under('vendors', 'vendor', 'product_vendor', 'vendor_id'),
            ErasedRows::under('vendors', 'vendor', 'product_barcode', 'supplier_id'),
        ];
    }

    public function references(): array
    {
        return [
            ErasureReference::archive('product', 'merged_into_id', 'product', 'A product merged away that a document names stands for the one kept, which stays with it.'),
            ErasureReference::archive('product_cost_change', 'vendor_id', 'vendor', 'What a product cost names the vendor it was bought from.'),
        ];
    }

    public function files(): array
    {
        return [
            new NamedFile('product_photo', 'original_file_id'),
            new NamedFile('product_photo', 'large_file_id'),
            new NamedFile('product_photo', 'small_file_id'),
        ];
    }
}
