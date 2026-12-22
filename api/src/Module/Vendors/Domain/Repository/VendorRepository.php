<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Domain\Repository;

use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface VendorRepository
{
    /** @return list<Vendor> one company's vendors, by number */
    public function ofCompany(Uuid $companyId): array;

    /** @return Page<Vendor> one page of the company's vendors that the search finds, in its order */
    public function search(Uuid $companyId, VendorSearch $search, PageRequest $page): Page;

    /**
     * The few ACTIVE vendors a person means while typing, by number. It matches on the same SEARCH_TEXT expression
     * the list does, so the same index serves it, and it counts nothing: a picker asks again on every keystroke, and
     * a total over a long book is the cost that buys nothing here (docs/SPEC.md § 7, 2026-09-17).
     *
     * @return list<Vendor>
     */
    public function pick(Uuid $companyId, string $words, int $limit): array;

    /**
     * The ids of the company's vendors whose own name holds the words, whatever their case and accents, retired ones
     * included and none merged away: what a list showing each record's vendor by its name today finds by that name.
     * Every one, uncapped, as a list finds every record; nothing under three characters, where a list reads a number.
     *
     * @return list<Uuid>
     */
    public function idsNamed(Uuid $companyId, string $words): array;

    /**
     * The vendors these ids name, retired ones included: an expense recorded last year still names who it was paid
     * to, and its form must be able to say so.
     *
     * @param list<Uuid> $ids
     *
     * @return list<Vendor>
     */
    public function ofIdsInCompany(array $ids, Uuid $companyId): array;

    /** Null for a vendor that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Vendor;

    /**
     * The company's vendors merged away into one of these.
     *
     * @param list<Uuid> $ids
     *
     * @return list<Vendor>
     */
    public function mergedInto(array $ids, Uuid $companyId): array;

    public function ofNumberInCompany(string $number, Uuid $companyId): ?Vendor;

    /**
     * The vendor read again under a row lock held until the transaction ends, as a write no form made must read it: it
     * waits for another write of the vendor instead of being refused for it. Outside a transaction it refuses.
     */
    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Vendor;

    /** The same, by the vendor's number. */
    public function lockedOfNumberInCompany(string $number, Uuid $companyId): ?Vendor;

    public function save(Vendor $vendor): void;
}
