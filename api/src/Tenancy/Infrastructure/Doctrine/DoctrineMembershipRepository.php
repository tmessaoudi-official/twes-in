<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineMembershipRepository implements MembershipRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function anyCompanyRequiresMfa(Uuid $userId): bool
    {
        // One query, no limit: this decides whether an account is allowed to work at all, so it must not be
        // answerable by a page of results that happened to stop early.
        return (bool) $this->entityManager->createQuery(
            'SELECT COUNT(m.id) FROM '.Membership::class.' m JOIN m.company c WHERE m.user = :user AND c.mfaRequired = true',
        )->setParameter('user', $userId, 'uuid')->getSingleScalarResult();
    }

    public function holdsAnyRoleNamed(Uuid $userId, array $roleNames): bool
    {
        if ([] === $roleNames) {
            return false;
        }

        return (bool) $this->entityManager->createQuery(
            'SELECT COUNT(m.id) FROM '.Membership::class.' m JOIN m.role r WHERE m.user = :user AND r.name IN (:names)',
        )->setParameter('user', $userId, 'uuid')->setParameter('names', $roleNames, ArrayParameterType::STRING)->getSingleScalarResult();
    }

    public function ofUser(Uuid $userId, int $limit): array
    {
        // By company name: the switcher is a menu, and a row a sign-in touched must not move in it.
        /** @var list<Membership> $memberships */
        $memberships = $this->entityManager->createQuery(
            'SELECT m, c FROM '.Membership::class.' m JOIN m.company c WHERE m.user = :user ORDER BY c.name ASC, c.id ASC',
        )->setParameter('user', $userId, 'uuid')->setMaxResults($limit)->getResult();

        return $memberships;
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(Membership::class)->findBy(['company' => $companyId], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    public function lockedOfCompany(Uuid $companyId): array
    {
        /** @var list<Membership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()->select('m')->from(Membership::class, 'm')
            ->where('m.company = :company')->setParameter('company', $companyId, 'uuid')
            // By id, as every holder of several members takes them, so two of them wait rather than block each other.
            ->orderBy('m.id', \SortDirection::Ascending)
            ->getQuery()
            // SELECT … FOR UPDATE, which Doctrine refuses outside a transaction; the refresh hint replaces what an
            // earlier read of the request left in memory, a role changed since included.
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $memberships;
    }

    public function ofUsers(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }
        /** @var list<Membership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()->select('m', 'c', 'r')->from(Membership::class, 'm')
            ->join('m.company', 'c')->join('m.role', 'r')
            ->where('m.user IN (:users)')->setParameter('users', $userIds, ArrayParameterType::STRING)
            ->getQuery()->getResult();

        return $memberships;
    }

    public function companyIdsOf(Uuid $userId): array
    {
        // Ids and no membership read into memory: one there keeps naming the account, and refuses it being removed.
        $ids = $this->entityManager->createQuery('SELECT IDENTITY(m.company) FROM '.Membership::class.' m WHERE m.user = :user ORDER BY m.id ASC')
            ->setParameter('user', $userId, 'uuid')->getSingleColumnResult();

        return array_values(\array_map(static fn (mixed $id): Uuid => Uuid::fromString(Rows::text($id)), $ids));
    }

    public function ownersOfCompanies(array $companyIds): array
    {
        if ([] === $companyIds) {
            return [];
        }
        /** @var list<Membership> $owners */
        $owners = $this->entityManager->createQueryBuilder()->select('m', 'u')->from(Membership::class, 'm')
            ->join('m.user', 'u')->join('m.role', 'r')
            ->where('m.company IN (:companies)')->andWhere('r.name = :owner')
            ->setParameter('companies', $companyIds, ArrayParameterType::STRING)->setParameter('owner', Role::OWNER)
            ->orderBy('m.createdAt', \SortDirection::Ascending)->addOrderBy('m.id', \SortDirection::Ascending)->getQuery()->getResult();

        return $owners;
    }

    public function ofUserInCompany(Uuid $userId, Uuid $companyId): ?Membership
    {
        return $this->entityManager->getRepository(Membership::class)->findOneBy(['user' => $userId, 'company' => $companyId]);
    }

    public function toOpenAtSignIn(Uuid $userId): ?Membership
    {
        $membership = $this->entityManager->createQuery(
            'SELECT m, c FROM '.Membership::class.' m JOIN m.company c WHERE m.user = :user
             ORDER BY m.openedAtSignIn DESC, CASE WHEN m.lastUsedAt IS NULL THEN 1 ELSE 0 END, m.lastUsedAt DESC, c.name ASC, c.id ASC',
        )->setParameter('user', $userId, 'uuid')->setMaxResults(1)->getOneOrNullResult();

        return $membership instanceof Membership ? $membership : null;
    }

    public function countByRole(Uuid $companyId): array
    {
        /** @var list<array{roleId: Uuid|string, total: int|string}> $rows */
        $rows = $this->entityManager->createQuery(
            'SELECT IDENTITY(m.role) AS roleId, COUNT(m.id) AS total FROM '.Membership::class.' m WHERE m.company = :company GROUP BY m.role',
        )->setParameter('company', $companyId, 'uuid')->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            // IDENTITY() on a uuid column hydrates as a Uuid object here, not a string (docs/SPEC.md § 7, paged lists).
            $counts[(string) $row['roleId']] = (int) $row['total'];
        }

        return $counts;
    }

    public function holdersOfRole(Uuid $companyId, Uuid $roleId, int $limit): array
    {
        /** @var list<array{email: \Stringable|string}> $rows */
        $rows = $this->entityManager->createQuery(
            'SELECT u.email AS email FROM '.Membership::class.' m JOIN m.user u WHERE m.company = :company AND m.role = :role ORDER BY m.createdAt ASC, m.id ASC',
        )
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('role', $roleId, 'uuid')
            ->setMaxResults($limit)
            ->getArrayResult();

        // The column carries a custom `email` type, so it hydrates as the value object rather than as a string.
        return \array_map(static fn (array $row): string => (string) $row['email'], $rows);
    }

    public function save(Membership $membership): void
    {
        $this->entityManager->persist($membership);
        $this->entityManager->flush();
    }

    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
        $this->entityManager->flush();
    }
}
