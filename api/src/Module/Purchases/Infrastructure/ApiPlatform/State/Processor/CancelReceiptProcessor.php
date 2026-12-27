<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Purchases\Application\PurchaseOrderNotFound;
use App\Module\Purchases\Application\PurchaseOrderWorkflow;
use App\Module\Purchases\Application\Receivers\GoodsReceiptNotFound;
use App\Module\Purchases\Domain\Exception\PurchaseOrderTransitionRefused;
use App\Module\Purchases\Infrastructure\ApiPlatform\Output\PurchaseOrderView;
use App\Module\Purchases\Infrastructure\ApiPlatform\Resource\PurchaseOrderResource;
use App\Module\Purchases\Infrastructure\ApiPlatform\Security\PurchaseOrderPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * « Annuler cette réception » by whoever receives goods: the order answered as it now stands. What stands in the way is
 * refused on the whole request with its reason, naming the goods and the place.
 *
 * @implements ProcessorInterface<null, PurchaseOrderResource>
 */
final readonly class CancelReceiptProcessor implements ProcessorInterface
{
    public function __construct(private PurchaseOrderWorkflow $workflow, private PurchaseOrderView $view, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PurchaseOrderResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), PurchaseOrderPermission::RECEIVE);

        try {
            $order = $this->workflow->cancelReceipt(
                $company,
                CompanyPath::identifier($uriVariables, 'purchaseOrderId'),
                CompanyPath::identifier($uriVariables, 'receiptId'),
                $this->guard->may($company, ProductPermission::COST_READ),
                $this->guard->account()->getId(),
            );
        } catch (PurchaseOrderNotFound $absent) {
            throw new NotFoundHttpException('No such purchase order.', $absent);
        } catch (GoodsReceiptNotFound $absent) {
            throw new NotFoundHttpException('No such receipt of this purchase order.', $absent);
        } catch (PurchaseOrderTransitionRefused $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        }

        return $this->view->of($order);
    }
}
