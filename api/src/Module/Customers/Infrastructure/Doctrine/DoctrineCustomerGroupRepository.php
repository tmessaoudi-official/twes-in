<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Doctrine;

use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Customers\Domain\Repository\CustomerGroupRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineCustomerGroupRepository implements CustomerGroupRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(CustomerGroup::class)->findBy(['company' => $companyId], ['name' => 'ASC']);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?CustomerGroup
    {
        $group = $this->entityManager->find(CustomerGroup::class, $id);

        return null !== $group && $group->getCompany()->getId()->equals($companyId) ? $group : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?CustomerGroup
    {
        $group = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(CustomerGroup::class, 'c')
            ->where('c.id = :id')
            ->andWhere('c.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $group instanceof CustomerGroup ? $group : null;
    }

    public function ofNameInCompany(string $name, Uuid $companyId): ?CustomerGroup
    {
        return $this->entityManager->getRepository(CustomerGroup::class)->findOneBy(['company' => $companyId, 'name' => $name]);
    }

    public function save(CustomerGroup $group): void
    {
        $this->entityManager->persist($group);
        $this->entityManager->flush();
    }
}
