<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ModuleRegistry\Infrastructure\Doctrine;

use App\ModuleRegistry\Domain\Model\ModuleState;
use App\ModuleRegistry\Domain\Repository\ModuleStateRepository;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineModuleStateRepository implements ModuleStateRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(ModuleState::class)->findBy(['company' => $companyId], ['key' => 'ASC']);
    }

    public function lockedOfCompany(Uuid $companyId): array
    {
        // The company's own row: a module never switched has none of its own to hold.
        $this->entityManager->createQueryBuilder()->select('c.id')->from(Company::class, 'c')
            ->where('c.id = :company')->setParameter('company', $companyId, 'uuid')
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getArrayResult();
        /** @var list<ModuleState> $states */
        $states = $this->entityManager->createQueryBuilder()->select('s')->from(ModuleState::class, 's')
            ->where('s.company = :company')->setParameter('company', $companyId, 'uuid')
            ->orderBy('s.key', \SortDirection::Ascending)
            // Over what the request read before the lock, which another switch may have changed since.
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $states;
    }

    public function ofKeyInCompany(string $key, Uuid $companyId): ?ModuleState
    {
        return $this->entityManager->getRepository(ModuleState::class)->findOneBy(['company' => $companyId, 'key' => $key]);
    }

    public function save(ModuleState $state): void
    {
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }
}
