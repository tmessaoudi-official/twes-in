<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Doctrine;

use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Shared\Infrastructure\Doctrine\HeldTree;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineStockLocationRepository implements StockLocationRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofCompany(Uuid $companyId): array
    {
        // Each place's rectangle comes with it, since the list says which floor it is on: one read, not one per place drawn.
        return Rows::entities($this->entityManager->createQueryBuilder()
            ->select('l', 's')
            ->from(StockLocation::class, 'l')
            ->leftJoin('l.spot', 's')
            ->where('l.company = :company')
            ->setParameter('company', $companyId)
            ->orderBy('l.code', \SortDirection::Ascending)
            ->addOrderBy('l.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult(), StockLocation::class);
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        return [] === $ids ? [] : $this->entityManager->getRepository(StockLocation::class)->findBy(['id' => $ids, 'company' => $companyId]);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockLocation
    {
        $location = $this->entityManager->find(StockLocation::class, $id);

        return null !== $location && $location->getCompany()->getId()->equals($companyId) ? $location : null;
    }

    public function defaultOf(Uuid $establishmentId): ?StockLocation
    {
        return $this->entityManager->getRepository(StockLocation::class)->findOneBy(['establishment' => $establishmentId, 'isDefault' => true]);
    }

    public function ofCodeInEstablishment(string $code, Uuid $establishmentId): ?StockLocation
    {
        return $this->entityManager->getRepository(StockLocation::class)->findOneBy(['establishment' => $establishmentId, 'code' => $code]);
    }

    public function ofCodeInCompany(string $code, Uuid $companyId): array
    {
        return $this->entityManager->getRepository(StockLocation::class)->findBy(['company' => $companyId, 'code' => $code], ['id' => 'ASC']);
    }

    public function drawnInCompany(Uuid $companyId): array
    {
        /** @var list<StockLocation> $drawn */
        $drawn = $this->entityManager->createQueryBuilder()
            ->select('l', 's', 'a')
            ->from(StockLocation::class, 'l')
            // An inner join is the filter: a location drawn nowhere has no rectangle to return.
            ->join('l.spot', 's')
            ->join('s.area', 'a')
            ->where('l.company = :company')
            ->setParameter('company', $companyId)
            ->orderBy('l.code', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $drawn;
    }

    public function countChildren(Uuid $locationId): int
    {
        return $this->entityManager->getRepository(StockLocation::class)->count(['parent' => $locationId]);
    }

    public function childCounts(Uuid $companyId): array
    {
        return Rows::counts($this->entityManager->createQueryBuilder()
            ->select('IDENTITY(l.parent) AS id', 'COUNT(l.id) AS counted')
            ->from(StockLocation::class, 'l')
            ->where('l.company = :company')
            ->andWhere('l.parent IS NOT NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->groupBy('l.parent')
            ->getQuery()
            ->getArrayResult());
    }

    public function holdTree(Uuid $companyId): void
    {
        HeldTree::hold($this->entityManager->getConnection(), 'stock_location', $companyId);
    }

    public function readLineAgain(StockLocation $location): void
    {
        HeldTree::readAgain($this->entityManager, $location, static fn (StockLocation $at): ?StockLocation => $at->getParent());
    }

    public function save(StockLocation $location): void
    {
        $this->entityManager->persist($location);
        $this->entityManager->flush();
    }
}
