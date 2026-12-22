<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Domain\ValueObject;

use App\Shared\Domain\ValueObject\DateRange;
use Symfony\Component\Uid\Uuid;

/**
 * What a quotes list asks for: words found in the number, the customer's own reference, the customer as the quote
 * recorded them or who answered, whatever their case and accents (under three characters, the exact number only), the
 * statuses and the customers wanted, the issue day as an interval, and the order. The values of one filter are OR'd and different
 * filters are AND'd. A draft has no issue day yet, so an interval leaves the drafts out, and it is searchable by the
 * customer's reference but not by the customer's name, copied onto the quote when it is sent: pick the customer.
 */
final readonly class QuoteSearch
{
    public const array SORTS = ['number', 'customer', 'issueDate', 'validUntil', 'status'];

    /**
     * @param list<QuoteStatus>           $statuses
     * @param list<Uuid>                  $customers
     * @param array<string, 'asc'|'desc'> $order          one of SORTS per key, in the order it applies
     * @param list<Uuid>                  $customersNamed the customers the list shows by a name holding the words, whose
     *                                                    documents the words find too; empty, only what the documents hold
     * @param bool                        $expired        « Expiré » is among the statuses wanted, OR'd with them: what the status column shows
     *                                                    for a sent quote past its validity, and not a status the quote holds
     * @param bool                        $invoiced       « Facturé » likewise: an accepted quote on an invoice that still stands
     * @param ?\DateTimeImmutable         $today          the company's own day, which says what expired; the use case sets it, and
     *                                                    `$invoicesGone`, before a search or its counts reach the repository
     * @param list<Uuid>                  $invoicesGone   the invoices accepted quotes name that no longer stand
     */
    public function __construct(
        public ?string $text = null,
        public array $statuses = [],
        public array $customers = [],
        public array $order = [],
        public ?DateRange $issueDate = null,
        public array $customersNamed = [],
        public bool $expired = false,
        public bool $invoiced = false,
        public ?\DateTimeImmutable $today = null,
        public array $invoicesGone = [],
    ) {
    }

    /**
     * The same search finding too the documents of these customers, whom the list shows by a name holding the words.
     *
     * @param list<Uuid> $customersNamed
     */
    public function withCustomersNamed(array $customersNamed): self
    {
        return clone($this, ['customersNamed' => $customersNamed]);
    }

    /** The same search with no status named, which is what a status chip's count is made under. */
    public function withoutStatus(): self
    {
        return clone($this, ['statuses' => [], 'expired' => false, 'invoiced' => false, 'order' => []]);
    }

    /** The same search asking only for what expired: what the « Expiré » chip would list. */
    public function onlyExpired(): self
    {
        return clone($this->withoutStatus(), ['expired' => true]);
    }

    /** The same search asking only for what is invoiced: what the « Facturé » chip would list. */
    public function onlyInvoiced(): self
    {
        return clone($this->withoutStatus(), ['invoiced' => true]);
    }

    /**
     * The same search judging what expired by this day, and what is invoiced without the invoices that stand no more.
     *
     * @param list<Uuid> $invoicesGone
     */
    public function judgedBy(\DateTimeImmutable $today, array $invoicesGone): self
    {
        return clone($this, ['today' => $today, 'invoicesGone' => $invoicesGone]);
    }
}
