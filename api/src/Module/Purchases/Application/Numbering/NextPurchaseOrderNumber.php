<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Application\Numbering;

use App\Module\Purchases\Application\PurchaseOrderNotFound;
use App\Module\Purchases\Application\PurchaseOrderWorkflow;
use App\Module\Purchases\Domain\Exception\PurchaseOrderTransitionRefused;
use App\Module\Purchases\Domain\Repository\PurchaseOrderRepository;
use App\Tenancy\Application\Numbering\NextNumber;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The number a draft would carry if it were sent now, said on the question before sending, as an invoice's is before
 * issuing: every document numbered for good says what it is about to number. Nothing is taken.
 */
final readonly class NextPurchaseOrderNumber
{
    public function __construct(private PurchaseOrderRepository $orders, private NextNumber $next)
    {
    }

    /**
     * @throws PurchaseOrderNotFound
     * @throws PurchaseOrderTransitionRefused
     * @throws NoNumberingSeries              when the order's establishment numbers no purchase order
     * @throws InvalidNumbering               when the company's day comes before the month of the series' last number
     */
    public function of(Company $company, Uuid $id): string
    {
        $order = $this->orders->ofIdInCompany($id, $company->getId()) ?? throw new PurchaseOrderNotFound();
        $order->assertDraft('is numbered', sending: true);

        return $this->next->of($company, $order->getEstablishment(), PurchaseOrderWorkflow::DOCUMENT_TYPE);
    }
}
