<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Inventory;

use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use Symfony\Component\Uid\Uuid;

/** Answers the inventory's `IssuedInvoices` port out of this module, within the company asked about only. */
final readonly class RepositoryIssuedInvoices implements IssuedInvoices
{
    public function __construct(private InvoiceRepository $invoices)
    {
    }

    public function issued(Uuid $companyId, Uuid $invoiceId): ?InvoiceIssued
    {
        $invoice = $this->invoices->ofIdInCompany($invoiceId, $companyId);
        if (null === $invoice || !$invoice->getStatus()->isIssued()) {
            return null;
        }

        return $invoice->issuedEvent();
    }

    public function creditNotesOf(Uuid $companyId, Uuid $invoiceId): array
    {
        $invoice = $this->invoices->ofIdInCompany($invoiceId, $companyId);

        return null === $invoice ? [] : self::issuedCorrections([$invoice, ...$this->others($companyId, $invoiceId)]);
    }

    public function sharingGoods(Uuid $companyId, Uuid $invoiceId): array
    {
        return \array_map(static fn (Invoice $invoice): InvoiceIssued => $invoice->issuedEvent(), $this->others($companyId, $invoiceId));
    }

    public function creditNotesOfDeliveredLines(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $built = $this->invoices->carryingDeliveryNoteLines($companyId, $deliveryNoteLineIds);

        return self::issuedCorrections([...$built, ...array_merge([], ...\array_map(fn (Invoice $invoice): array => $this->others($companyId, $invoice->getId()), $built))]);
    }

    /** @return list<Invoice> the other issued invoices of its goods */
    private function others(Uuid $companyId, Uuid $invoiceId): array
    {
        return $this->invoices->withCorrectionsOfIdsInCompany($this->invoices->idsSharingGoods($companyId, $invoiceId), $companyId);
    }

    /**
     * @param list<Invoice> $invoices
     *
     * @return list<InvoiceIssued> each credit note once, though two of the invoices share their goods
     */
    private static function issuedCorrections(array $invoices): array
    {
        $issued = [];
        foreach ($invoices as $invoice) {
            foreach ($invoice->getCorrections() as $credit) {
                if ($credit->getStatus()->isIssued()) {
                    $issued[$credit->getId()->toRfc4122()] ??= $credit->issuedEvent();
                }
            }
        }

        return array_values($issued);
    }
}
