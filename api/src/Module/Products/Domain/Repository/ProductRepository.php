<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Domain\Repository;

use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface ProductRepository
{
    /**
     * @param list<Uuid> $ids
     *
     * @return list<Product> those of the company among these ids, in no particular order
     */
    public function ofIdsInCompany(array $ids, Uuid $companyId): array;

    /** @return list<Product> one company's products, by reference */
    public function ofCompany(Uuid $companyId): array;

    /**
     * The other ACTIVE products of the company in the same substitution group, by reference; the group's name is matched
     * whatever its case. None when the product is in no group.
     *
     * @return list<Product>
     */
    public function substitutesOf(Product $product): array;

    /** @return list<array{name: string, products: int}> the company's groups by name, each with how many products carry it, those merged into another left out */
    public function substitutionGroups(Uuid $companyId): array;

    /** @return Page<Product> one page of the company's products that the search finds, in its order */
    public function search(Uuid $companyId, ProductSearch $search, PageRequest $page): Page;

    /**
     * The first few ACTIVE products a person picking one in a form would mean, by reference. It searches on the same
     * expression the list does, so the same index serves it, and it counts nothing: a picker asks again on every
     * keystroke, and a total over a large catalogue is the cost that buys nothing here (docs/SPEC.md § 7, 2026-09-17).
     *
     * `$kind` narrows to one kind of product. It exists for the stock picker, which offers only goods: whether stock
     * is KEPT of a product also depends on a setting, which no WHERE clause can express, so the caller finishes the
     * filtering itself — this is the half that can be done in the database, and doing it here is what keeps the
     * caller's scan short enough to be honest about.
     *
     * @return list<Product>
     */
    public function pick(Uuid $companyId, string $words, int $limit, ?ProductKind $kind = null): array;

    /**
     * How many of the company's products the words find as `pick` finds them, active or switched off as `$active` says
     * (null for both), of one kind or any: what a picker says it did not offer when it offers nothing. Asked only then,
     * so the count it costs is paid once, never per keystroke. Those merged into another are left out as the list leaves
     * them: nobody could find one there, nor switch it back on.
     */
    public function countMatching(Uuid $companyId, string $words, ?bool $active, ?ProductKind $kind = null): int;

    /** Null for a product that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Product;

    /**
     * The product read again under a row lock held until the transaction ends, as a write must read it: another
     * write of the same product waits instead of being refused at the flush for a version saved in between.
     */
    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Product;

    public function ofReferenceInCompany(string $reference, Uuid $companyId): ?Product;

    /** The first product of the company, by reference, whose name is this one whatever its case; null when none. */
    public function ofNameInCompany(string $name, Uuid $companyId): ?Product;

    /**
     * The one code of the company under this match key (`Barcode::key`, `Barcode::keyOf` for a scanned string), with
     * its product, or null. Matched EXACTLY, unlike words: a scan is a code, never part of one.
     */
    public function barcodeOfKeyInCompany(string $key, Uuid $companyId): ?ProductBarcode;

    /** How many products, active or not, the category holds directly, those merged into another left out as the list leaves them. */
    public function countInCategory(Uuid $categoryId): int;

    /** @return array<string, int> by category id, what `countInCategory` answers for each that holds any */
    public function countsByCategory(Uuid $companyId): array;

    public function save(Product $product): void;
}
