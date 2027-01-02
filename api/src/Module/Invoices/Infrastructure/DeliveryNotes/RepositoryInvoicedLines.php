<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\DeliveryNotes;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\DeliveryNotes\Application\Invoicing\CarryingInvoice;
use App\Module\DeliveryNotes\Application\Invoicing\InvoicedLines;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use Symfony\Component\Uid\Uuid;

/** Answers the delivery notes' `InvoicedLines` port from this module's invoices. */
final readonly class RepositoryInvoicedLines implements InvoicedLines
{
    public function __construct(private InvoiceRepository $invoices)
    {
    }

    public function taken(Uuid $companyId, array $deliveryNoteLineIds, bool $issuedOnly = false): array
    {
        return $this->invoices->invoicedQuantities($companyId, $deliveryNoteLineIds, $issuedOnly);
    }

    public function carrying(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $carrying = [];
        foreach ($this->takenBy($companyId, $deliveryNoteLineIds) as [$invoice, $taken]) {
            if ([] !== $taken) {
                $carrying[] = new CarryingInvoice($invoice->getId(), $invoice->getNumber(), $invoice->getStatus()->value, array_keys($taken), $invoice->isCreditedWhole());
            }
        }

        return $carrying;
    }

    public function discounts(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $given = [];
        foreach ($this->takenBy($companyId, $deliveryNoteLineIds) as [, $taken]) {
            foreach ($taken as $line => $part) {
                if (0 !== Decimal::of($part['discount'])->compare(0)) {
                    $given[$line] = (string) Decimal::of($given[$line] ?? '0')->add(Decimal::of($part['discount']));
                }
            }
        }

        return $given;
    }

    /**
     * @param list<Uuid> $deliveryNoteLineIds
     *
     * @return list<array{Invoice, array<string, array{quantity: string, discount: string}>}> each invoice with what it
     *                                                                                        takes of the lines asked about
     */
    private function takenBy(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $asked = array_flip(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $deliveryNoteLineIds));

        return \array_map(static fn (Invoice $invoice): array => [$invoice, array_intersect_key($invoice->takenOfDeliveryNotes(), $asked)], $this->invoices->carryingDeliveryNoteLines($companyId, $deliveryNoteLineIds));
    }
}
