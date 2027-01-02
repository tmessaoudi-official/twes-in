<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockLocationResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<StockLocationResource> */
final readonly class StockLocationCollectionProvider implements ProviderInterface
{
    public function __construct(private ManageStockLocations $manage, private CompanyGuard $guard)
    {
    }

    /** @return list<StockLocationResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);

        // The two counts of every location read once for the list, not once per row.
        ['children' => $children, 'movements' => $movements] = $this->manage->counts($company);

        return \array_map(static function (StockLocation $location) use ($children, $movements): StockLocationResource {
            $id = $location->getId()->toRfc4122();

            return StockLocationResource::of($location, $children[$id] ?? 0, $movements[$id] ?? 0);
        }, $this->manage->list($company));
    }
}
