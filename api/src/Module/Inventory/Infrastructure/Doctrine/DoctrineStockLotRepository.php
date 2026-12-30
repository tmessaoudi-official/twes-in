<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Doctrine;

use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineStockLotRepository implements StockLotRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function save(StockLot $lot): void
    {
        $this->entityManager->persist($lot);
        $this->entityManager->flush();
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockLot
    {
        return $this->entityManager->getRepository(StockLot::class)->findOneBy(['id' => $id, 'company' => $companyId]);
    }

    public function heldOfIdInCompany(Uuid $id, Uuid $companyId): ?StockLot
    {
        $lot = $this->entityManager->createQueryBuilder()
            ->select('l')
            ->from(StockLot::class, 'l')
            ->where('l.id = :id')
            ->andWhere('l.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $lot instanceof StockLot ? $lot : null;
    }

    public function ofCode(Uuid $productId, string $code): ?StockLot
    {
        return $this->entityManager->getRepository(StockLot::class)->findOneBy(['product' => $productId, 'code' => $code]);
    }

    public function ofProduct(Uuid $productId): array
    {
        return $this->entityManager->getRepository(StockLot::class)->findBy(['product' => $productId], ['code' => 'ASC']);
    }

    public function codesOf(Uuid $productId, Uuid $companyId): array
    {
        /** @var list<string> $codes */
        $codes = $this->entityManager->createQueryBuilder()
            ->select('l.code')
            ->from(StockLot::class, 'l')
            ->where('l.product = :product')
            ->andWhere('l.company = :company')
            ->setParameter('product', $productId, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->getSingleColumnResult();

        return $codes;
    }

    /** A transaction-scoped advisory lock, as for stock: the lot's row may not exist yet, so there is no row to lock. */
    public function lock(Uuid $productId, string $code): void
    {
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ['lot:'.$productId->toRfc4122().':'.$code],
        );
    }
}
