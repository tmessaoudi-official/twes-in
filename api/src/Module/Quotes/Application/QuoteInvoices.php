<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

use App\Module\Quotes\Domain\Model\Quote;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The invoices an accepted quote is drafted into. A port this module owns, answered by the invoices', which keep the
 * drafts, so neither calls into the other. Both run inside the caller's transaction.
 */
interface QuoteInvoices
{
    /**
     * A new draft invoice of the quote's customer and establishment carrying its lines, its reference, its printed notes
     * and its discount, the invoice's own document taxes added as any draft's are, and the quote's issued deposits given
     * back. A deposit still a draft refuses it, and so does one credited in part: issued or cancelled first, or credited
     * whole, neither is left out unseen.
     *
     * @return Uuid the draft's id
     *
     * @throws QuoteInvoicingRefused when the invoice refuses what the quote says
     */
    public function draftFrom(Quote $quote, ?Uuid $actorUserId): Uuid;

    /**
     * The quote's lines added after those an open draft invoice of its customer and establishment already has, and its
     * issued deposits given back there; what the draft says otherwise is kept. Refused for a quote with a discount on
     * the whole: spread over every line of the invoice, it would move tax from one rate to another.
     *
     * @throws QuoteTargetInvoiceNotFound when the invoice is not the company's
     * @throws QuoteTargetInvoiceNotDraft when it is issued or cancelled
     * @throws QuoteInvoicingRefused      on `invoiceId` when it is a deposit, a credit note, or another customer's or
     *                                    establishment's; on `discountAmount`, `deposits`, or what the invoice refuses
     */
    public function addTo(Quote $quote, Uuid $invoiceId, ?Uuid $actorUserId): void;

    /**
     * A new draft deposit invoice (facture d'acompte) for a share of the quote, a percentage or an amount tax included:
     * one line per set of taxes the quote's lines carry, each that share of what those lines come to after the quote's
     * discount, so the quote's deposits never go beyond it.
     *
     * @return Uuid the draft's id
     *
     * @throws QuoteInvoicingRefused on `depositPercentage` or `depositAmount` when the share leaves the quote short
     */
    public function depositFrom(Quote $quote, ?string $percentage, ?string $amount, ?Uuid $actorUserId): Uuid;

    /**
     * The deposit invoices drawn from these quotes of one company, cancelled drafts included, the oldest first.
     *
     * @param list<Uuid> $quoteIds
     *
     * @return array<string, list<QuoteDeposit>> by quote id; a quote with none is absent
     */
    public function depositsOf(Company $company, array $quoteIds): array;

    /** The invoice while it stands; null once it is cancelled, credited whole or no longer the company's. */
    public function standingOf(Company $company, Uuid $invoiceId): ?StandingInvoice;

    /**
     * Which of these invoices of one company still stand, read at once for a page of quotes.
     *
     * @param list<Uuid> $invoiceIds
     *
     * @return array<string, StandingInvoice> by invoice id; one cancelled, credited whole or gone is absent
     */
    public function standing(Company $company, array $invoiceIds): array;

    /**
     * What of these quotes' goods went out with an invoice credited whole since, or with one made in its place, and never
     * came back: a note of the quote does not hand them over again.
     *
     * @param list<Quote> $quotes of one company
     *
     * @return array<string, string> decimal quantities by quote line id; a line none of whose goods is out is absent
     */
    public function goodsAlreadyOut(Company $company, array $quotes): array;
}
