<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Domain\Repository;

use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface CustomerRepository
{
    /** @return list<Customer> one company's customers, by number */
    public function ofCompany(Uuid $companyId): array;

    /** @return Page<Customer> one page of the company's customers that the search finds, in its order */
    public function search(Uuid $companyId, CustomerSearch $search, PageRequest $page): Page;

    /**
     * The first few ACTIVE customers a person picking one in a form would mean, by number. It searches on the same
     * expression the list does, so the same index serves it, and it counts nothing: a picker asks again on every
     * keystroke, and a total over a large book of customers is the cost that buys nothing here (§ 7, 2026-09-17).
     *
     * @return list<Customer>
     */
    public function pick(Uuid $companyId, string $words, int $limit): array;

    /**
     * The customers whose documents show a name holding the words: each customer so named today, a deactivated one too,
     * and every customer merged into it, whose documents show the customer kept; the own name of a customer merged away
     * is shown nowhere. Uncapped, as it narrows a list rather than fills a picker; none for words too short to search.
     *
     * @return list<Uuid>
     */
    public function idsShownAs(Uuid $companyId, string $words): array;

    /**
     * Those of these ids that belong to the company, in no particular order. Unlike `pick`, it does NOT leave out a
     * customer that has been deactivated: a document written last year still names who it was for.
     *
     * @param list<Uuid> $ids
     *
     * @return list<Customer>
     */
    public function ofIdsInCompany(array $ids, Uuid $companyId): array;

    /** Null for a customer that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Customer;

    /**
     * The customer read again under a row lock held until the transaction ends; null when the company has none by this
     * id. Outside a transaction it refuses.
     */
    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Customer;

    public function ofNumberInCompany(string $number, Uuid $companyId): ?Customer;

    /** The same, held as `lockedOfIdInCompany` holds one: what a file's row changes is read once nobody else changes it. */
    public function lockedOfNumberInCompany(string $number, Uuid $companyId): ?Customer;

    /** How many customers, active or not, belong to the group, those merged into another left out as the list leaves them. */
    public function countInGroup(Uuid $groupId): int;

    public function save(Customer $customer): void;
}
