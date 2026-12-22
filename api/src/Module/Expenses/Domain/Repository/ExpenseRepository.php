<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Domain\Repository;

use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface ExpenseRepository
{
    /**
     * One page of a company's expenses, searched, narrowed and sorted by the database.
     *
     * @return Page<Expense>
     */
    public function search(Uuid $companyId, ExpenseSearch $search, PageRequest $page): Page;

    /**
     * How many expenses each status chip of the list would show under the same words, vendor and category, the status
     * left aside (docs/SPEC.md § 7, 2026-09-26), and how many in all.
     *
     * @return array{all: int, statuses: array<string, int>} every status named, in the enum's order
     */
    public function statusCounts(Uuid $companyId, ExpenseSearch $search): array;

    /**
     * A company's expenses paid from one day included to another excluded, by day of payment, then as they were
     * written down.
     *
     * @return list<Expense>
     */
    public function paidBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): array;

    /**
     * What a company's recorded and paid expenses came to, taxes included, by day of the expense from one day included
     * to another excluded. A draft is not counted: it is not in the books yet.
     */
    public function recordedGrossBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): string;

    /** Null for an expense that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Expense;

    /**
     * The same expense read again and held until the current transaction ends, so what is decided on its status, its files
     * included, still holds once written. Outside a transaction it refuses.
     */
    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Expense;

    public function save(Expense $expense): void;
}
