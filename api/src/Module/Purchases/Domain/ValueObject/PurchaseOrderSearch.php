<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Domain\ValueObject;

use App\Shared\Domain\ValueObject\DateRange;
use Symfony\Component\Uid\Uuid;

/**
 * What an orders list asks for: words found in the number, the vendor's name, the one the order saved or the one the
 * list shows, or who received its goods, whatever their case and accents (under three characters, the exact number
 * only), the statuses and vendors wanted, the issue and expected days as intervals, and the order. The values of one filter are OR'd and different filters are AND'd. A draft has no issue day yet, so an
 * interval on it leaves the drafts out.
 */
final readonly class PurchaseOrderSearch
{
    public const array SORTS = ['number', 'vendor', 'issueDate', 'expectedOn', 'status'];

    /**
     * @param list<PurchaseOrderStatus>   $statuses
     * @param list<Uuid>                  $vendors
     * @param array<string, 'asc'|'desc'> $order        one of SORTS per key, in the order it applies
     * @param array<string, string>       $vendorNames  the name each vendor goes by on the company's screens, by its id, which
     *                                                  a sort by vendor reads; empty, each order sorts by the name it saved
     * @param list<Uuid>                  $vendorsNamed the vendors whose name on the company's screens holds the words, whose
     *                                                  orders the words find too; empty, only the names the orders saved
     */
    public function __construct(
        public ?string $text = null,
        public array $statuses = [],
        public array $vendors = [],
        public array $order = [],
        public ?DateRange $issueDate = null,
        public ?DateRange $expectedOn = null,
        public array $vendorNames = [],
        public array $vendorsNamed = [],
    ) {
    }

    /**
     * The same search narrowed to these vendors instead.
     *
     * @param list<Uuid> $vendors
     */
    public function forVendors(array $vendors): self
    {
        return new self($this->text, $this->statuses, $vendors, $this->order, $this->issueDate, $this->expectedOn, $this->vendorNames, $this->vendorsNamed);
    }

    /**
     * The same search sorting a vendor by the name it goes by on the company's screens.
     *
     * @param array<string, string> $vendorNames
     */
    public function withVendorNames(array $vendorNames): self
    {
        return new self($this->text, $this->statuses, $this->vendors, $this->order, $this->issueDate, $this->expectedOn, $vendorNames, $this->vendorsNamed);
    }

    /**
     * The same search finding too the orders of these vendors, whose name on the company's screens holds the words.
     *
     * @param list<Uuid> $vendorsNamed
     */
    public function withVendorsNamed(array $vendorsNamed): self
    {
        return new self($this->text, $this->statuses, $this->vendors, $this->order, $this->issueDate, $this->expectedOn, $this->vendorNames, $vendorsNamed);
    }

    public function sortsByVendor(): bool
    {
        return isset($this->order['vendor']);
    }

    /** The same search with no status named, which is what a status chip's count is made under. */
    public function withoutStatus(): self
    {
        return new self($this->text, [], $this->vendors, [], $this->issueDate, $this->expectedOn, [], $this->vendorsNamed);
    }
}
