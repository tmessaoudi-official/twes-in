<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Doctrine;

use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;

/**
 * What a statement means by an issued invoice and an open one, written once for every figure, list, report and watch
 * that reads them, on the alias `i`; each statement adds its company and its document types. `InvoiceRulesTest` refuses
 * a copy written by hand.
 */
final class InvoiceRules
{
    /** Issued and standing: issuing writes the amount due, which no draft has, and a cancelled one was a withdrawn draft. Binds `:cancelled`. */
    public const string ISSUED = 'i.status <> :cancelled AND i.amount_due IS NOT NULL';

    /** Open: in an open status with something left to pay, as an invoice issued with nothing to pay waits for nothing. Binds `:open`. */
    public const string OPEN = 'i.status IN (:open) AND i.amount_due > 0';

    /** `OPEN` in Doctrine's query language, for the list and what reads through its search. Binds `:open`. */
    public const string OPEN_DQL = 'i.status IN (:open) AND i.amountDue > 0';

    /** What `:open` binds, as `ArrayParameterType::STRING`. */
    public const array OPEN_STATUSES = [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value];

    /** The statuses `ISSUED` leaves, for a statement or a list's filter that names them: `InvoiceStatus::isIssued`. */
    public const array ISSUED_STATUSES = [...self::OPEN_STATUSES, InvoiceStatus::Paid->value];

    /** The others: a draft, and a draft withdrawn. */
    public const array UNISSUED_STATUSES = [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value];

    /**
     * Keeps, of the taxes `t` an invoice's breakdown froze, the VATs: one of the lines a tax was charged on names a
     * component of that family. `LIMIT 1` holds the question to the invoices the statement keeps; asked as an `EXISTS`,
     * the planner, which counts a hundred taxes in every breakdown, read every line of every company to answer it.
     * Binds `:vat`.
     */
    public const string VAT_AMONG_BREAKDOWN = 'CROSS JOIN LATERAL (
                 SELECT 1 FROM invoice_line l JOIN invoice_line_tax lt ON lt.line_id = l.id JOIN tax_component c ON c.id = lt.tax_component_id
                 WHERE l.invoice_id = i.id AND lt.code = t ->> \'code\' AND c.family = :vat LIMIT 1
             ) vat';

    /** What `:cancelled` binds. */
    public const string CANCELLED = InvoiceStatus::Cancelled->value;
}
