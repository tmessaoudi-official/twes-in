<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\ValueObject;

use App\Shared\Domain\ValueObject\DateRange;
use Symfony\Component\Uid\Uuid;

/**
 * What a delivery notes list asks for (docs/SPEC.md § 7, lists at scale): words found in the number, the customer's
 * own reference, the customer as the note recorded them or who received the goods, whatever their case and accents
 * (under three characters, the exact number only), the statuses and the customers wanted, the issue and delivery days as intervals, and the
 * order (combinable filters, docs/SPEC.md § 7, 2026-10-06). The values of one filter are OR'd and different filters are
 * AND'd. A draft has no issue day yet, so an interval on it leaves the drafts out.
 *
 * The searchable text is the note's own, so that one trigram index answers it. A DRAFT is therefore searchable by the
 * customer's reference but not by the customer's name: the name is copied onto the note when it is validated. Pick the
 * customer to narrow a draft list — that is what `customers` is for.
 */
final readonly class DeliveryNoteSearch
{
    public const array SORTS = ['number', 'customer', 'issueDate', 'deliveryDate', 'status'];

    /**
     * @param list<DeliveryNoteStatus>    $statuses
     * @param list<Uuid>                  $customers
     * @param array<string, 'asc'|'desc'> $order          one of SORTS per key, in the order it applies
     * @param string                      $timezone       the company's, which a delivery's day is read in
     * @param list<Uuid>                  $customersNamed the customers the list shows by a name holding the words, whose
     *                                                    documents the words find too; empty, only what the documents hold
     */
    public function __construct(
        public ?string $text = null,
        public array $statuses = [],
        public array $customers = [],
        public array $order = [],
        public ?DateRange $issueDate = null,
        public ?DateRange $deliveryDate = null,
        public string $timezone = 'UTC',
        public array $customersNamed = [],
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
        return new self($this->text, [], $this->customers, [], $this->issueDate, $this->deliveryDate, $this->timezone, $this->customersNamed);
    }
}
