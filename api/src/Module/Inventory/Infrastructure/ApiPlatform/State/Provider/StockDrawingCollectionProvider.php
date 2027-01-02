<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\StockMap\DrawStockMap;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMap\StockDrawingResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Venue\Application\VenueAreaNotFound;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<StockDrawingResource> */
final readonly class StockDrawingCollectionProvider implements ProviderInterface
{
    public function __construct(private DrawStockMap $map, private CompanyGuard $guard)
    {
    }

    /** @return list<StockDrawingResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);

        try {
            $drawn = $this->map->drawingsOf($company, CompanyPath::identifier($uriVariables, 'floorId'));
        } catch (VenueAreaNotFound $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        }

        return \array_map(static fn (StockLocation $location): StockDrawingResource => StockDrawingResource::ofDrawn($location), $drawn);
    }
}
