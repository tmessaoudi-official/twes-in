<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

final class InMemoryProducts implements ProductRepository
{
    /** @var list<Product> */
    public array $products = [];

    public function substitutesOf(Product $product): array
    {
        $group = $product->getDetails()->substitutionGroup;
        if (null === $group) {
            return [];
        }

        return array_values(array_filter($this->ofCompany($product->getCompany()->getId()), static fn (Product $p) => $p->isActive() && !$p->getId()->equals($product->getId()) && mb_strtolower($group) === mb_strtolower($p->getDetails()->substitutionGroup ?? '')));
    }

    public function substitutionGroups(Uuid $companyId): array
    {
        $groups = [];
        foreach ($this->ofCompany($companyId) as $product) {
            $name = $product->getDetails()->substitutionGroup;
            if (null !== $name && !$product->isMergedAway()) {
                $key = mb_strtolower($name);
                $groups[$key] = ['name' => $groups[$key]['name'] ?? $name, 'products' => ($groups[$key]['products'] ?? 0) + 1];
            }
        }
        ksort($groups);

        return array_values($groups);
    }

    public function ofCompany(Uuid $companyId): array
    {
        $mine = array_values(array_filter($this->products, static fn (Product $p) => $p->getCompany()->getId()->equals($companyId)));
        usort($mine, static fn (Product $a, Product $b) => $a->getReference() <=> $b->getReference());

        return $mine;
    }

    /** Narrows as the database does, but for the price; sorts by reference only, which is all the unit tests ask for. */
    public function search(Uuid $companyId, ProductSearch $search, PageRequest $page): Page
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Product $p) use ($search): bool {
            $details = $p->getDetails();

            return (InMemorySearch::finds($search->text, $p->getReference(), [$details->name]) || self::holds($p, $search->text))
                && ([] === $search->kinds || \in_array($details->kind, $search->kinds, true))
                && ([] === $search->trackings || \in_array($p->getTracking(), $search->trackings, true))
                && ([] === $search->categories || \in_array($p->getCategory()?->getId()->toRfc4122(), \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->categories), true))
                && (null === $search->active || $p->isActive() === $search->active);
        }));

        return new Page(\array_slice($found, $page->offset(), $page->size), \count($found), $page);
    }

    public function pick(Uuid $companyId, string $words, int $limit, ?ProductKind $kind = null): array
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Product $p) use ($words, $kind): bool {
            $details = $p->getDetails();

            return $p->isActive()
                && (null === $kind || $details->kind === $kind)
                && (InMemorySearch::finds($words, $p->getReference(), [$details->name]) || self::holds($p, $words));
        }));
        // A code spelled whole comes first, as in the database.
        usort($found, static fn (Product $a, Product $b): int => [!self::holds($a, $words), $a->getReference()] <=> [!self::holds($b, $words), $b->getReference()]);

        return \array_slice($found, 0, $limit);
    }

    public function countMatching(Uuid $companyId, string $words, ?bool $active, ?ProductKind $kind = null): int
    {
        if ('' === trim($words)) {
            return 0;
        }

        return \count(array_filter($this->ofCompany($companyId), static fn (Product $p): bool => !$p->isMergedAway()
            && (null === $active || $p->isActive() === $active)
            && (null === $kind || $p->getDetails()->kind === $kind)
            && (InMemorySearch::finds($words, $p->getReference(), [$p->getDetails()->name]) || self::holds($p, $words))));
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);

        return array_values(array_filter($this->ofCompany($companyId), static fn (Product $product): bool => \in_array($product->getId()->toRfc4122(), $wanted, true)));
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Product
    {
        return $this->ofIdInCompany($id, $companyId);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Product
    {
        foreach ($this->ofCompany($companyId) as $product) {
            if ($product->getId()->equals($id)) {
                return $product;
            }
        }

        return null;
    }

    public function ofNameInCompany(string $name, Uuid $companyId): ?Product
    {
        foreach ($this->ofCompany($companyId) as $product) {
            if (mb_strtolower($product->getDetails()->name) === mb_strtolower($name)) {
                return $product;
            }
        }

        return null;
    }

    public function ofReferenceInCompany(string $reference, Uuid $companyId): ?Product
    {
        foreach ($this->ofCompany($companyId) as $product) {
            if ($product->getReference() === $reference) {
                return $product;
            }
        }

        return null;
    }

    public function barcodeOfKeyInCompany(string $key, Uuid $companyId): ?ProductBarcode
    {
        foreach ($this->ofCompany($companyId) as $product) {
            foreach ($product->getBarcodes() as $row) {
                if ($row->getMatchKey() === $key) {
                    return $row;
                }
            }
        }

        return null;
    }

    private static function holds(Product $product, ?string $words): bool
    {
        $key = Barcode::keyOf($words ?? '');

        return '' !== $key && [] !== array_filter($product->getBarcodes(), static fn (ProductBarcode $row): bool => $row->getMatchKey() === $key);
    }

    public function countInCategory(Uuid $categoryId): int
    {
        return \count(array_filter($this->products, static fn (Product $p) => !$p->isMergedAway() && true === $p->getCategory()?->getId()->equals($categoryId)));
    }

    public function countsByCategory(Uuid $companyId): array
    {
        $counts = [];
        foreach ($this->products as $one) {
            $id = $one->getCategory()?->getId()->toRfc4122();
            if (null !== $id && !$one->isMergedAway() && $one->getCompany()->getId()->equals($companyId)) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function save(Product $product): void
    {
        if (!\in_array($product, $this->products, true)) {
            $this->products[] = $product;
        }
    }
}
