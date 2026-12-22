<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Doctrine;

use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\Gs1Scan;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductSearch;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\Intervals;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Doctrine\SearchText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineProductRepository implements ProductRepository
{
    /**
     * The words of `:text`, found through idx_product_search: the index is built on this very SEARCH_TEXT expression.
     * A product's codes are not in it (docs/SPEC.md § 7, 2026-09-22): a code is found whole, through the company's
     * unique key on it, and added to the words as `OR p.id = :code` — two indexes PostgreSQL combines, where a joined
     * LIKE over the codes would read every row.
     */
    public const string MATCHES_WORDS = "SEARCH_TEXT(p.reference, p.name) LIKE CONCAT('%', SEARCH_TEXT(:text), '%')";
    /** A name whatever its case, found through idx_product_name, which is built on this very LOWER expression. */
    public const string NAMED = 'LOWER(p.name) = LOWER(:name)';
    private const array SORTED_BY = ['reference' => 'p.reference', 'name' => 'p.name', 'kind' => 'p.kind', 'category' => 'c.name', 'isActive' => 'p.isActive'];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function substitutesOf(Product $product): array
    {
        $group = $product->getDetails()->substitutionGroup;
        if (null === $group) {
            return [];
        }
        $found = $this->entityManager->createQueryBuilder()
            ->select('p')->from(Product::class, 'p')
            ->where('p.company = :company')->setParameter('company', $product->getCompany()->getId(), 'uuid')
            ->andWhere('LOWER(p.substitutionGroup) = :group')->setParameter('group', mb_strtolower($group))
            ->andWhere('p.isActive = true')
            ->andWhere('p.id <> :self')->setParameter('self', $product->getId(), 'uuid')
            ->orderBy('p.reference')
            ->getQuery()->getResult();

        return Rows::entities($found, Product::class);
    }

    public function substitutionGroups(Uuid $companyId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT MIN(substitution_group COLLATE "C") AS name, COUNT(*) AS products FROM product p WHERE company_id = :company AND substitution_group IS NOT NULL AND NOT ('.KeptRecords::mergedAway('p').') GROUP BY lower(substitution_group) ORDER BY lower(substitution_group)',
            ['company' => $companyId->toRfc4122()],
        );

        return array_map(static fn (array $row): array => ['name' => Rows::text($row['name']), 'products' => Rows::int($row['products'])], $rows);
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(Product::class)->findBy(['company' => $companyId], ['reference' => 'ASC']);
    }

    public function search(Uuid $companyId, ProductSearch $search, PageRequest $page): Page
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('p', 'c')->from(Product::class, 'p')
            ->leftJoin('p.category', 'c')
            ->where('p.company = :company')->setParameter('company', $companyId, 'uuid')
            // A product merged away is listed as the product kept, which is listed already.
            ->andWhere('p.mergedInto IS NULL');
        $this->matchWords($query, $companyId, TypedText::trimmed($search->text ?? ''));
        if ([] !== $search->kinds) {
            $query->andWhere('p.kind IN (:kinds)')
                ->setParameter('kinds', array_map(static fn (ProductKind $each): string => $each->value, $search->kinds), ArrayParameterType::STRING);
        }
        if (null !== $search->active) {
            $query->andWhere('p.isActive = :active')->setParameter('active', $search->active);
        }
        if ([] !== $search->trackings) {
            $query->andWhere('p.tracking IN (:trackings)')
                ->setParameter('trackings', array_map(static fn (ProductTracking $each): string => $each->value, $search->trackings), ArrayParameterType::STRING);
        }
        if ([] !== $search->categories) {
            $query->andWhere('p.category IN (:categoryIds)')
                ->setParameter('categoryIds', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->categories), ArrayParameterType::STRING);
        }
        Intervals::amounts($query, 'p.unitPriceNet', 'price', $search->unitPriceNet);
        if (null !== $search->checkScope && null !== $search->toCheck) {
            $any = ProductCheckRules::anyOf($search->checkScope);
            $query->andWhere($search->toCheck ? $any : 'NOT '.$any);
        }
        if (null !== $search->checkScope && [] !== $search->checkReasons) {
            $query->andWhere(ProductCheckRules::anyOf($search->checkScope, $search->checkReasons));
        }
        ListOrder::apply($query, $search->order, self::SORTED_BY, ['category'], 'p.reference')
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<Product> $products */
        $products = iterator_to_array($paginator, false);
        $this->loadWhatARowShows($products);

        return new Page($products, \count($paginator), $page);
    }

    /**
     * A row answers its unit, its codes and its vendors by name, which « À vérifier » also asks. Read in one statement for the whole page, they cost the same for 1 row or
     * 100, where walking them row by row cost 17 statements for 6 rows (Doctrine, "Improving performance": fetch joins;
     * audit PF-07). The query only fills products already in memory.
     *
     * @param list<Product> $products
     */
    private function loadWhatARowShows(array $products): void
    {
        if ([] === $products) {
            return;
        }
        $this->entityManager
            ->createQuery('SELECT p, u, b, v, vv FROM '.Product::class.' p JOIN p.unit u LEFT JOIN p.barcodes b LEFT JOIN p.vendors v LEFT JOIN v.vendor vv WHERE p.id IN (:ids)')
            ->setParameter('ids', array_map(static fn (Product $product): string => $product->getId()->toRfc4122(), $products), ArrayParameterType::STRING)
            ->getResult();
    }

    public function pick(Uuid $companyId, string $words, int $limit, ?ProductKind $kind = null): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('p')->from(Product::class, 'p')
            ->where('p.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('p.isActive = true');
        if (null !== $kind) {
            $query->andWhere('p.kind = :kind')->setParameter('kind', $kind->value);
        }
        $code = $this->matchWords($query, $companyId, TypedText::trimmed($words));
        if (null !== $code) {
            // A scan is exact, so the product it names is the first offered: that is what lets Enter take it.
            $query->addSelect('CASE WHEN p.id = :code THEN 0 ELSE 1 END AS HIDDEN exact')->orderBy('exact', \SortDirection::Ascending);
        }

        /** @var list<Product> $products */
        $products = $query->addOrderBy('p.reference', \SortDirection::Ascending)->setMaxResults($limit)->getQuery()->getResult();

        return $products;
    }

    public function countMatching(Uuid $companyId, string $words, ?bool $active, ?ProductKind $kind = null): int
    {
        $words = TypedText::trimmed($words);
        if ('' === $words) {
            return 0;
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')->from(Product::class, 'p')
            ->where('p.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('p.mergedInto IS NULL');
        if (null !== $active) {
            $query->andWhere('p.isActive = :active')->setParameter('active', $active);
        }
        if (null !== $kind) {
            $query->andWhere('p.kind = :kind')->setParameter('kind', $kind->value);
        }
        $this->matchWords($query, $companyId, $words);

        return Rows::int($query->getQuery()->getSingleScalarResult());
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        return [] === $ids ? [] : $this->entityManager->getRepository(Product::class)->findBy(['id' => $ids, 'company' => $companyId]);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Product
    {
        $product = $this->entityManager->find(Product::class, $id);

        return null !== $product && $product->getCompany()->getId()->equals($companyId) ? $product : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Product
    {
        $product = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Product::class, 'p')
            ->where('p.id = :id')
            ->andWhere('p.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            // SELECT … FOR UPDATE, which Doctrine refuses outside a transaction; the refresh hint replaces whatever an
            // earlier read of the row in this request left in memory with what the lock just read.
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $product instanceof Product ? $product : null;
    }

    public function ofReferenceInCompany(string $reference, Uuid $companyId): ?Product
    {
        return $this->entityManager->getRepository(Product::class)->findOneBy(['company' => $companyId, 'reference' => $reference]);
    }

    public function ofNameInCompany(string $name, Uuid $companyId): ?Product
    {
        /** @var Product|null $product */
        $product = $this->entityManager->createQueryBuilder()
            ->select('p')->from(Product::class, 'p')
            ->where('p.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere(self::NAMED)->setParameter('name', $name)
            ->orderBy('p.reference', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $product;
    }

    public function barcodeOfKeyInCompany(string $key, Uuid $companyId): ?ProductBarcode
    {
        return $this->entityManager->getRepository(ProductBarcode::class)->findOneBy(['company' => $companyId, 'matchKey' => $key]);
    }

    /**
     * Narrows the query to what the words find, or to the product one of whose codes they spell exactly, a GS1 scan
     * by its GTIN.
     *
     * @return Uuid|null the product the words name by one of its codes
     */
    private function matchWords(QueryBuilder $query, Uuid $companyId, string $words): ?Uuid
    {
        if ('' === $words) {
            return null;
        }
        // A GS1 scan is looked up by the GTIN of its (01): the lot and serial it carries are no part of the product.
        $code = $this->barcodeOfKeyInCompany(Barcode::keyOf(Gs1Scan::read($words)->code()), $companyId)?->getProduct()->getId();
        $byCode = null === $code ? '' : ' OR p.id = :code';
        if (mb_strlen($words) >= SearchText::SHORTEST) {
            $query->andWhere('('.self::MATCHES_WORDS.$byCode.')')->setParameter('text', SearchText::escapeLike($words));
        } else {
            $query->andWhere('(LOWER(p.reference) = LOWER(:reference)'.$byCode.')')->setParameter('reference', $words);
        }
        if (null !== $code) {
            $query->setParameter('code', $code, 'uuid');
        }

        return $code;
    }

    public function countInCategory(Uuid $categoryId): int
    {
        return $this->entityManager->getRepository(Product::class)->count(['category' => $categoryId, 'mergedInto' => null]);
    }

    public function countsByCategory(Uuid $companyId): array
    {
        return Rows::counts($this->entityManager->createQueryBuilder()
            ->select('IDENTITY(p.category) AS id', 'COUNT(p.id) AS counted')
            ->from(Product::class, 'p')
            ->where('p.company = :company')
            ->andWhere('p.category IS NOT NULL')
            ->andWhere('p.mergedInto IS NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->groupBy('p.category')
            ->getQuery()
            ->getArrayResult());
    }

    public function save(Product $product): void
    {
        $this->entityManager->persist($product);
        $this->entityManager->flush();
    }
}
