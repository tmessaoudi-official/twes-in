<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Inventory\Application\ReceiptCost\CorrectReceiptCost;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\ValueObject\CostBasis;
use App\Module\Inventory\Infrastructure\ApiPlatform\Output\MovementVendorNames;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\ReceiptCostCorrectionResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMovementResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<ReceiptCostCorrectionResource, StockMovementResource> */
final readonly class CorrectReceiptCostProcessor implements ProcessorInterface
{
    public function __construct(private CorrectReceiptCost $correct, private CompanyGuard $guard, private MovementVendorNames $vendorNames)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StockMovementResource
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        $this->guard->companyForActing($companyId, StockPermission::WRITE);
        $company = $this->guard->companyForActing($companyId, ProductPermission::COST_READ);

        try {
            $receipt = $this->correct->handle($company, CompanyPath::identifier($uriVariables, 'movementId'), $data->unitCost, $data->replaces, null === $data->applyCost ? null : CostBasis::from($data->applyCost), $this->guard->account()->getId());
        } catch (StockMovementNotFound $absent) {
            throw new NotFoundHttpException('No such stock movement.', $absent);
        } catch (StockMovementCostKnown $known) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $known->getMessage(), $known->reason, $known->params, $known);
        } catch (InvalidStockMovement $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return StockMovementResource::of($receipt, $this->vendorNames->asRecorded($company));
    }
}
