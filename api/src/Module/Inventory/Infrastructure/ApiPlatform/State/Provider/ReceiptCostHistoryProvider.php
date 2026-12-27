<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\ReceiptCost\ReadReceiptCostHistory;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\ReceiptCostHistoryResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<ReceiptCostHistoryResource> */
final readonly class ReceiptCostHistoryProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private ReadReceiptCostHistory $read)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ReceiptCostHistoryResource
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        $this->guard->companyForActing($companyId, StockPermission::READ);
        $company = $this->guard->companyForActing($companyId, ProductPermission::COST_READ);

        try {
            return ReceiptCostHistoryResource::of($this->read->read($company, CompanyPath::identifier($uriVariables, 'movementId')));
        } catch (StockMovementNotFound $absent) {
            throw new NotFoundHttpException('No such receipt.', $absent);
        }
    }
}
