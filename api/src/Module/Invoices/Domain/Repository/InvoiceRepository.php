<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\Repository;

use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\ValueObject\InvoiceSearch;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface InvoiceRepository
{
    /** @return list<Invoice> one company's invoices and credit notes, the newest first */
    public function ofCompany(Uuid $companyId): array;

    /**
     * One page of a company's invoices and credit notes, searched, narrowed and ordered by the database.
     *
     * @return Page<Invoice>
     */
    public function search(Uuid $companyId, InvoiceSearch $search, PageRequest $page): Page;

    /**
     * How many documents each status of the list would show under the search, its own status left aside, with
     * `overdue` answered by the list's rule on the company's day: the chips of « Factures » (docs/SPEC.md § 7,
     * 2026-09-26). `all` is every status together; overdue documents are counted in their own status too.
     *
     * @return array{all: int, statuses: array<string, int>}
     */
    public function statusCounts(Uuid $companyId, InvoiceSearch $search, \DateTimeImmutable $today): array;

    /**
     * What a customer's overdue invoices still have due on a day, how many they are and the earliest due day among
     * them, by the very rule the overdue chip lists with.
     *
     * @return array{amount: string, count: int, oldestDueDate: ?\DateTimeImmutable}
     */
    public function overdueOf(Uuid $companyId, Uuid $customerId, \DateTimeImmutable $today): array;

    /**
     * Every overdue invoice of the company on a day, by the overdue chip's rule, the longest late first: what a reminder
     * run reads, a row each, without loading the documents. The customer of an invoice made out to a customer merged into
     * another is the customer kept.
     *
     * @return list<array{invoiceId: Uuid, number: string, customerId: Uuid, customerName: string, dueDate: \DateTimeImmutable, amountDue: string}>
     */
    public function overdueRows(Uuid $companyId, \DateTimeImmutable $today): array;

    /** Null for an invoice that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Invoice;

    /**
     * Those of the ids that are the company's invoices, in one read, in no particular order; another company's and an
     * unknown id are left out alike.
     *
     * @param list<Uuid> $ids
     *
     * @return list<Invoice>
     */
    public function ofIdsInCompany(array $ids, Uuid $companyId): array;

    /**
     * As `ofIdsInCompany`, each with its credit notes and what tells whether they credit the whole of it, read at once.
     *
     * @param list<Uuid> $ids
     *
     * @return list<Invoice>
     */
    public function withCorrectionsOfIdsInCompany(array $ids, Uuid $companyId): array;

    /**
     * Those of these ids whose document of the company was neither cancelled nor given a credit note, a draft one
     * included: what stands without reading it whole.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, ?string> by id, the number of each: null on a draft
     */
    public function uncorrectedOfIdsInCompany(array $ids, Uuid $companyId): array;

    /** The company's invoice created last that is not a cancelled draft, which a design preview shows; credit notes aside. */
    public function latestOfCompany(Uuid $companyId): ?Invoice;

    /** The same, its row held until the transaction this runs in ends; outside a transaction it refuses. */
    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Invoice;

    /**
     * The company's invoices holding any of these lines, in id order; with `$locked`, their rows held until the
     * transaction this runs in ends, in that order, so two requests holding the same invoices wait rather than deadlock.
     *
     * @param list<Uuid> $lineIds
     *
     * @return list<Invoice>
     */
    public function ofLineIdsInCompany(array $lineIds, Uuid $companyId, bool $locked): array;

    /**
     * The company's invoices that are not cancelled with a line invoicing any of these delivery note lines; credit notes
     * never invoice one. One credited whole is among them: what it still takes is its own to say
     * (`Invoice::takenOfDeliveryNotes`).
     *
     * @param list<Uuid> $deliveryNoteLineIds
     *
     * @return list<Invoice>
     */
    public function carryingDeliveryNoteLines(Uuid $companyId, array $deliveryNoteLineIds): array;

    /**
     * How much of each delivery note line the company's invoices already take: the sum of the quantities of the lines
     * that name it, on invoices that are not cancelled, drafts included since a draft holds what it took, and of one
     * credited whole only the goods its credit notes brought back into stock (`Invoice::takenOfDeliveryNotes`). With
     * `$issuedOnly` the drafts are left out, which is what decides whether a note has been invoiced; `$except` leaves out the
     * invoice being revised, whose own lines are not taken from what it may take.
     *
     * @param list<Uuid> $deliveryNoteLineIds
     *
     * @return array<string, string> decimal quantities by delivery note line id; a line no invoice takes is absent
     */
    public function invoicedQuantities(Uuid $companyId, array $deliveryNoteLineIds, bool $issuedOnly = false, ?Uuid $except = null): array;

    /**
     * The company's invoices with a line giving this deposit invoice back that still take it off what they charge:
     * neither cancelled nor credited whole. A credit note reversing one is not among them.
     *
     * @return list<Invoice>
     */
    public function givingBack(Uuid $companyId, Uuid $depositId): array;

    /**
     * The company's deposit invoices drafted from these quotes, cancelled drafts included, the oldest first.
     *
     * @param list<Uuid> $quoteIds
     *
     * @return list<Invoice>
     */
    public function depositsOfQuotes(Uuid $companyId, array $quoteIds): array;

    /**
     * The issued invoices drafted from any of these quotes as a whole, deposits and credit notes left out, with what
     * their credit notes gave back, the oldest first. One a quote was added to is its other origin's, and not among them: the quote names it.
     *
     * @param list<Uuid> $quoteIds
     *
     * @return list<Invoice>
     */
    public function issuedOfQuotes(Uuid $companyId, array $quoteIds): array;

    /**
     * The issued invoices whose goods one invoice shares: each it says its goods left with, or that says so of it, and
     * theirs in turn, in the order of their ids; itself left out.
     *
     * @return list<Uuid>
     */
    public function idsSharingGoods(Uuid $companyId, Uuid $invoiceId): array;

    /** Whether a document of this type of the company already carries this number. */
    public function numberTaken(Uuid $companyId, InvoiceType $type, string $number): bool;

    public function save(Invoice $invoice): void;

    /**
     * The numbered documents of the company that keep no PDF yet, the oldest numbered first: what failed to be stored when
     * it was issued, for the worker to store.
     *
     * @return list<array{id: Uuid, number: string}> each with its number, read with it so a failure is named without reading it again
     */
    public function numberedWithoutPdf(Uuid $companyId, int $limit): array;
}
