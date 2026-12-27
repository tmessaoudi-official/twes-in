<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Repository;

use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanySearch;
use Symfony\Component\Uid\Uuid;

interface CompanyRepository
{
    public function ofId(Uuid $id): ?Company;

    /** The same, its row held until the transaction this runs in ends; outside a transaction it refuses. */
    public function lockedOfId(Uuid $id): ?Company;

    /** The same, read again and kept as it is until the transaction ends: who changes it waits, who reads it so does not. */
    public function sharedOfId(Uuid $id): ?Company;

    public function ofName(string $name): ?Company;

    /** Whether a company holds the name, `$except` aside; one refused before it ever opened gives its own back. */
    public function nameIsTaken(string $name, ?Uuid $except = null): bool;

    /** Holds the name until the transaction this runs in ends: another opening a company under it waits, and then finds it. */
    public function holdName(string $name): void;

    /** @return list<Company> every company, by name */
    public function all(): array;

    /**
     * One page of the companies the platform's operators list, narrowed and sorted in the database.
     *
     * @return Page<Company>
     */
    public function search(CompanySearch $search, PageRequest $page): Page;

    public function save(Company $company): void;

    /**
     * @return list<Company> the companies closed down whose last day kept is before $day and whose owners were told of
     *                       their removal, the earliest first
     */
    public function closedDownKeptUntilBefore(\DateTimeImmutable $day): array;

    /**
     * @return list<Company> the companies closed down whose last day kept falls before $before, past ones included, and
     *                       whose owners were not yet told, the earliest first
     */
    public function closedDownNearingRemoval(\DateTimeImmutable $before): array;

    /**
     * Keeps that its owners were told it is soon removed, and the last day kept they were told, without touching the
     * company's version.
     */
    public function removalTold(Company $company, \DateTimeImmutable $now, \DateTimeImmutable $keptUntil): void;

    /**
     * Deletes the company and every row that is its own, in one statement the database's cascades carry through. The
     * database keeps issued invoices but for a company it releases: one closed down whose keeping time ended before
     * $today, or a demo sandbox's; any other is refused there and nothing is removed.
     */
    public function removeWhole(Company $company, \DateTimeImmutable $today): void;
}
