<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Export;

use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Products\Application\Check\ProductCheckScopes;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductSearch;
use App\Module\Products\Infrastructure\ApiPlatform\Payload\ProductSearchReader;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/**
 * Every product the products list shows under what the screen asked, in its order, a page read at a time: what each file
 * taken out of that list is made of.
 */
final readonly class ProductsListed
{
    private const int BATCH = 200;

    public function __construct(private ManageProducts $manage, private ProductCheckScopes $checkScopes, private CompanyGuard $guard)
    {
    }

    /** @return iterable<int, Product> */
    public function each(Company $company, ExportQuery $query): iterable
    {
        $search = ProductSearchReader::read($query->parameters(), $query->text(), $query->order(ProductSearch::SORTS));
        $search = $this->checkScopes->scoped($company, $search, $this->guard->may($company, ProductPermission::COST_READ));

        for ($page = 1;; ++$page) {
            $answer = $this->manage->search($company, $search, new PageRequest($page, self::BATCH));
            foreach ($answer->items as $product) {
                yield $product;
            }
            if ($page * self::BATCH >= $answer->total || [] === $answer->items) {
                return;
            }
        }
    }
}
