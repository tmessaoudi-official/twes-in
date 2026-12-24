<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use App\Module\Invoices\Domain\Event\InvoiceIssued;
use Symfony\Component\Uid\Uuid;

/**
 * What an issued invoice or credit note said when it was issued, built again so its stock move can be made again after
 * the one its listener ran failed. A port this module owns, answered by the invoices', so neither calls into the other.
 */
interface IssuedInvoices
{
    /** Null for a document of another company, or one never issued, which moves no stock. */
    public function issued(Uuid $companyId, Uuid $invoiceId): ?InvoiceIssued;

    /**
     * What each issued credit note correcting this invoice, or another of the same goods, said when it was issued, so a sale moved after them can bring
     * back what their returns found no sale for. Empty for an invoice of another company.
     *
     * @return list<InvoiceIssued>
     */
    public function creditNotesOf(Uuid $companyId, Uuid $invoiceId): array;

    /**
     * What each other issued invoice of the same goods said when it was issued: one that found them out already since
     * this one was credited, or that had taken them out before it. Goods a credit note returns may have left with any.
     *
     * @return list<InvoiceIssued>
     */
    public function sharingGoods(Uuid $companyId, Uuid $invoiceId): array;

    /**
     * What each issued credit note correcting an invoice built from these delivery note lines, or another of the same
     * goods, said when it was issued, so a note's move made after them can bring back what their returns found no sale for.
     *
     * @param list<Uuid> $deliveryNoteLineIds
     *
     * @return list<InvoiceIssued>
     */
    public function creditNotesOfDeliveredLines(Uuid $companyId, array $deliveryNoteLineIds): array;
}
