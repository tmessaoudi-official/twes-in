<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Doctrine;

use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Shared\Infrastructure\Doctrine\HeldTree;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineProductCategoryRepository implements ProductCategoryRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(ProductCategory::class)->findBy(['company' => $companyId], ['name' => 'ASC']);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?ProductCategory
    {
        $category = $this->entityManager->find(ProductCategory::class, $id);

        return null !== $category && $category->getCompany()->getId()->equals($companyId) ? $category : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?ProductCategory
    {
        $category = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(ProductCategory::class, 'c')
            ->where('c.id = :id')
            ->andWhere('c.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $category instanceof ProductCategory ? $category : null;
    }

    public function ofNameInCompany(string $name, Uuid $companyId): ?ProductCategory
    {
        return $this->entityManager->getRepository(ProductCategory::class)->findOneBy(['company' => $companyId, 'name' => $name]);
    }

    public function countChildren(Uuid $categoryId): int
    {
        return $this->entityManager->getRepository(ProductCategory::class)->count(['parent' => $categoryId]);
    }

    public function childCounts(Uuid $companyId): array
    {
        return Rows::counts($this->entityManager->createQueryBuilder()
            ->select('IDENTITY(c.parent) AS id', 'COUNT(c.id) AS counted')
            ->from(ProductCategory::class, 'c')
            ->where('c.company = :company')
            ->andWhere('c.parent IS NOT NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->groupBy('c.parent')
            ->getQuery()
            ->getArrayResult());
    }

    public function holdTree(Uuid $companyId): void
    {
        HeldTree::hold($this->entityManager->getConnection(), 'product_category', $companyId);
    }

    public function readLineAgain(ProductCategory $category): void
    {
        HeldTree::readAgain($this->entityManager, $category, static fn (ProductCategory $at): ?ProductCategory => $at->getParent());
    }

    public function save(ProductCategory $category): void
    {
        $this->entityManager->persist($category);
        $this->entityManager->flush();
    }
}
