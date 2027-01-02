<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\Valuation\StockValuationLine;
use App\Module\Inventory\Application\Valuation\ValueStock;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockValuationResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<StockValuationResource> */
final readonly class StockValuationProvider implements ProviderInterface
{
    public function __construct(private ValueStock $value, private CompanyGuard $guard)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): StockValuationResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);
        if (!$this->guard->may($company, ProductPermission::COST_READ)) {
            throw new NotFoundHttpException('Not found.');
        }
        $valuation = $this->value->handle($company);

        $resource = new StockValuationResource();
        $resource->total = $valuation->total;
        $resource->lines = \array_map(static fn (StockValuationLine $line): array => [
            'productId' => $line->productId,
            'productReference' => $line->productReference,
            'productName' => $line->productName,
            'unitCode' => $line->unitCode,
            'unitName' => $line->unitName,
            'quantity' => $line->quantity,
            'unitCost' => $line->unitCost,
            'value' => $line->value,
            'unvaluedQuantity' => $line->unvaluedQuantity,
            'estimatedQuantity' => $line->estimatedQuantity,
        ], $valuation->lines);
        $resource->estimated = $valuation->estimated;

        return $resource;
    }
}
