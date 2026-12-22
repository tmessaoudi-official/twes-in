<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockTotalResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Shared\Infrastructure\ApiPlatform\Payload\AskedIds;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<StockTotalResource> */
final readonly class StockTotalCollectionProvider implements ProviderInterface
{
    public function __construct(private KeepStock $stock, private CompanyGuard $guard, private AskedIds $askedIds)
    {
    }

    /** @return list<StockTotalResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);
        $rows = [];
        foreach ($this->stock->totalsOf($company, $this->askedIds->of($operation, 'productId')) as $productId => $quantity) {
            $row = new StockTotalResource();
            $row->productId = $productId;
            $row->quantity = $quantity;
            $rows[] = $row;
        }

        return $rows;
    }
}
