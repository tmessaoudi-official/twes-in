<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Inventory\Application\Reversal\TakeBackStockMovement;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementNotTakenBack;
use App\Module\Inventory\Infrastructure\ApiPlatform\Output\MovementVendorNames;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMovementResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * « Annuler ce mouvement » with stock.write. What stands in the way is refused on the whole request with its reason,
 * which the row's action words; the cost a receipt left is said with its figure only to a cost reader.
 *
 * @implements ProcessorInterface<null, StockMovementResource>
 */
final readonly class TakeBackStockMovementProcessor implements ProcessorInterface
{
    public function __construct(private TakeBackStockMovement $takeBack, private CompanyGuard $guard, private MovementVendorNames $vendorNames)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StockMovementResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::WRITE);

        try {
            $reversal = $this->takeBack->takeBack($company, CompanyPath::identifier($uriVariables, 'movementId'), $this->guard->account()->getId(), $this->guard->may($company, ProductPermission::COST_READ));
        } catch (StockMovementNotFound $absent) {
            throw new NotFoundHttpException('No such stock movement.', $absent);
        } catch (StockMovementNotTakenBack $refused) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $refused->getMessage(), $refused->reason, previous: $refused);
        } catch (InvalidStockMovement $refused) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        $resource = StockMovementResource::of($reversal, $this->vendorNames->asRecorded($company));
        $resource->reversible = false;

        return $resource;
    }
}
