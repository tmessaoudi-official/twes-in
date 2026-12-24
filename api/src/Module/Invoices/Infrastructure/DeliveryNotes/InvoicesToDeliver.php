<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\DeliveryNotes;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Module\DeliveryNotes\Application\Invoices\DeliverableInvoices;
use App\Module\DeliveryNotes\Application\Invoices\InvoiceLineToDeliver;
use App\Module\DeliveryNotes\Application\Invoices\InvoiceToDeliver;
use App\Module\Invoices\Application\Delivery\GoodsToDeliver;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Model\InvoiceLineTax;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * Answers the delivery notes' `DeliverableInvoices` port from this module's invoices: each with the lines whose goods it
 * billed itself, which left stock when it was issued, and what of each its issued credit notes took back into stock, as
 * `GoodsToDeliver` says them for the invoice's own page too. A line of an invoice discounted on the whole says all that was
 * taken off it, its own discount and its part of the whole's, as the invoice's totals share it.
 */
final readonly class InvoicesToDeliver implements DeliverableInvoices
{
    public function __construct(private InvoiceRepository $invoices, private InvoiceTotals $totals)
    {
    }

    public function ofId(Company $company, Uuid $invoiceId, bool $locked): ?InvoiceToDeliver
    {
        $invoice = $locked ? $this->invoices->lockedOfIdInCompany($invoiceId, $company->getId()) : $this->invoices->ofIdInCompany($invoiceId, $company->getId());

        return null === $invoice ? null : $this->toDeliver($invoice);
    }

    public function ofLines(Company $company, array $invoiceLineIds, bool $locked): array
    {
        return array_map($this->toDeliver(...), $this->invoices->ofLineIdsInCompany($invoiceLineIds, $company->getId(), $locked));
    }

    private function toDeliver(Invoice $invoice): InvoiceToDeliver
    {
        $returned = GoodsToDeliver::returned($invoice);
        $takenOff = $this->takenOffByTheWhole($invoice);

        return new InvoiceToDeliver(
            $invoice->getId(),
            $invoice->getNumber(),
            $invoice->getStatus()->isIssued(),
            InvoiceType::Invoice === $invoice->getType() && !$invoice->isDeposit(),
            $invoice->getCustomer(),
            $invoice->getEstablishment(),
            $invoice->getHeader()->customerReference,
            array_map(static fn (InvoiceLine $line): InvoiceLineToDeliver => new InvoiceLineToDeliver(
                $line->getId(),
                $line->getPosition(),
                $line->getProduct() ?? throw new \LogicException('A line of goods names its product.'),
                $line->getDescription(),
                $line->getQuantityLeaving(),
                $line->getUnit(),
                $line->getUnitPriceNet(),
                array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes()),
                $returned[$line->getId()->toRfc4122()] ?? '0.000',
                isset($takenOff[$line->getId()->toRfc4122()]) ? null : $line->getDiscountRate(),
                $takenOff[$line->getId()->toRfc4122()] ?? $line->getDiscountAmount(),
            ), GoodsToDeliver::lines($invoice)),
        );
    }

    /**
     * What an issued invoice discounted on the whole took off each line, by line id; none when it has no such discount,
     * or is a draft, which delivers nothing yet and may not be totalled.
     *
     * @return array<string, string>
     */
    private function takenOffByTheWhole(Invoice $invoice): array
    {
        $whole = $invoice->getHeader()->discountAmount;
        if (null === $whole || 0 === Decimal::of($whole)->compare(0) || InvoiceStatus::Draft === $invoice->getStatus()) {
            return [];
        }
        $figures = $this->totals->of($invoice)->lines;
        $takenOff = [];
        foreach ($invoice->getLines() as $index => $line) {
            $takenOff[$line->getId()->toRfc4122()] = Decimal::format(Decimal::of($figures[$index]->discount)->add(Decimal::of($figures[$index]->documentDiscount)), 3);
        }

        return $takenOff;
    }
}
