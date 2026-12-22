<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Domain\ValueObject;

use App\Shared\Domain\ValueObject\DateRange;
use App\Shared\Domain\ValueObject\DecimalRange;
use App\Shared\Domain\ValueObject\PaymentMethod;
use Symfony\Component\Uid\Uuid;

/**
 * What an expenses list asks for (docs/SPEC.md § 7, lists at scale, and 2026-10-06 00:15): words found in what the
 * expense is for or in the vendor's own reference on it, whatever their case and accents, then filters that combine:
 * the values of one are OR'd (several statuses, several vendors), different ones are AND'd, and the day and the amount
 * taxes included are intervals, each end inclusive.
 *
 * The searchable text is the expense's own, so that one trigram index answers it. The vendor's and the category's
 * names live on their own rows and are not copied here, so pick them to narrow the list — that is what `vendors` and
 * `categories` are for. A category stands for itself and every category under it: the use case widens it before the
 * search reaches the repository. Sorting by either reads the joined name, which no index has to answer because the
 * sort applies to one page.
 *
 * The due day is not among the sorts: it is the vendor's payment terms counted from the expense's day, worked out when
 * the expense is read and not a column of its own, so the database cannot order by it.
 */
final readonly class ExpenseSearch
{
    public const array SORTS = ['date', 'description', 'vendor', 'category', 'amountGross', 'status'];

    /**
     * @param list<ExpenseStatus>         $statuses         any of them; none is every status
     * @param list<Uuid>                  $vendors          any of them
     * @param list<Uuid>                  $categories       any of them, each standing for itself (the use case adds what sits under it)
     * @param array<string, 'asc'|'desc'> $order            one of SORTS per key, in the order it applies
     * @param list<PaymentMethod>         $paymentMethods   any of them; an expense not paid yet has none and is left out by any
     * @param bool|null                   $withheld         true: something was withheld when it was paid; false: nothing was; null: either
     * @param bool                        $vendorAsRecorded the vendor a row names, and sorts by, is the one recorded rather than the one kept for it
     * @param bool                        $late             « En retard » is among the statuses wanted, OR'd with them: what the
     *                                                      status column shows for an expense recorded, not yet paid and past its
     *                                                      due day, and not a status the expense holds
     * @param ?string                     $lateBefore       the first due day not late, YYYY-MM-DD, by the rule the badge reads; the
     *                                                      use case sets it, before a search or its counts reach the repository
     */
    public function __construct(
        public ?string $text = null,
        public array $statuses = [],
        public array $vendors = [],
        public array $categories = [],
        public array $order = [],
        public array $paymentMethods = [],
        public ?bool $withheld = null,
        public ?DateRange $date = null,
        public ?DecimalRange $amountGross = null,
        public bool $vendorAsRecorded = false,
        public bool $late = false,
        public ?string $lateBefore = null,
    ) {
    }

    /**
     * The same search under other categories: what the use case hands the repository once it has widened them.
     *
     * @param list<Uuid> $categories
     */
    public function withCategories(array $categories): self
    {
        return new self($this->text, $this->statuses, $this->vendors, $categories, $this->order, $this->paymentMethods, $this->withheld, $this->date, $this->amountGross, $this->vendorAsRecorded, $this->late, $this->lateBefore);
    }

    /** The same search whatever the status, which is what the status chips count under. */
    public function withoutStatus(): self
    {
        return new self($this->text, [], $this->vendors, $this->categories, [], $this->paymentMethods, $this->withheld, $this->date, $this->amountGross, $this->vendorAsRecorded, false, $this->lateBefore);
    }

    /** The same search asking only for what is late: what the « En retard » chip would list. */
    public function onlyLate(): self
    {
        return clone($this->withoutStatus(), ['late' => true]);
    }

    /** The same search judging what is late by this day, YYYY-MM-DD, the first due day that is not. */
    public function lateBefore(string $day): self
    {
        return clone($this, ['lateBefore' => $day]);
    }

    /** The same search naming each row's vendor as recorded, or as kept. */
    public function withVendorAsRecorded(bool $recorded): self
    {
        return new self($this->text, $this->statuses, $this->vendors, $this->categories, $this->order, $this->paymentMethods, $this->withheld, $this->date, $this->amountGross, $recorded, $this->late, $this->lateBefore);
    }
}
