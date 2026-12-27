<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Doctrine;

use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\RoleRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineRoleRepository implements RoleRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function builtIn(string $name): ?Role
    {
        return $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $name, 'company' => null]);
    }

    public function ofIdForCompany(Uuid $roleId, Uuid $companyId): ?Role
    {
        $role = $this->entityManager->getRepository(Role::class)->find($roleId);
        if (null === $role) {
            return null;
        }

        return $role->isBuiltIn() || true === $role->getCompany()?->getId()->equals($companyId) ? $role : null;
    }

    public function lockedOfIdForCompany(Uuid $roleId, Uuid $companyId): ?Role
    {
        $role = $this->ofIdForCompany($roleId, $companyId);
        if (null !== $role) {
            // The whole row again, as it is once whoever was writing it, or naming it, is done.
            $this->entityManager->refresh($role, LockMode::PESSIMISTIC_WRITE);
        }

        return $role;
    }

    public function forCompany(Uuid $companyId): array
    {
        /** @var list<Role> $roles */
        $roles = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Role::class, 'r')
            ->where('r.company IS NULL OR r.company = :company')
            ->setParameter('company', $companyId, 'uuid')
            // The built-in five come first and in rank order, which is neither alphabetical nor insertion order;
            // ordering in SQL rather than in PHP keeps the one answer every reader of this list wants.
            ->orderBy('CASE WHEN r.company IS NULL THEN 0 ELSE 1 END', \SortDirection::Ascending)
            ->addOrderBy(\sprintf("CASE r.name WHEN '%s' THEN 0 WHEN '%s' THEN 1 WHEN '%s' THEN 2 WHEN '%s' THEN 3 WHEN '%s' THEN 4 ELSE 5 END", Role::OWNER, Role::ADMIN, Role::MEMBER, Role::CLERK, Role::ACCOUNTANT), \SortDirection::Ascending)
            ->addOrderBy('r.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $roles;
    }

    public function ofNameForCompany(string $name, Uuid $companyId): ?Role
    {
        foreach ($this->forCompany($companyId) as $role) {
            if ($role->getName() === $name) {
                return $role;
            }
        }

        return null;
    }

    public function nameIsTaken(Uuid $companyId, string $name, ?Uuid $except = null): bool
    {
        foreach ($this->forCompany($companyId) as $role) {
            if ($role->getName() === $name && !(null !== $except && $role->getId()->equals($except))) {
                return true;
            }
        }

        return false;
    }

    public function save(Role $role): void
    {
        $this->entityManager->persist($role);
        $this->entityManager->flush();
    }

    public function remove(Role $role): void
    {
        $this->entityManager->remove($role);
        $this->entityManager->flush();
    }
}
