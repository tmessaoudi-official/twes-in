<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Doctrine;

use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Repository\InvitationRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineInvitationRepository implements InvitationRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofId(Uuid $id): ?Invitation
    {
        return $this->entityManager->find(Invitation::class, $id);
    }

    public function ofTokenHash(string $tokenHash): ?Invitation
    {
        return $this->entityManager->getRepository(Invitation::class)->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function pendingFor(Uuid $companyId, string $email): ?Invitation
    {
        return $this->entityManager->getRepository(Invitation::class)
            ->findOneBy(['company' => $companyId, 'email' => $email, 'acceptedAt' => null]);
    }

    public function lockedOfId(Uuid $id): ?Invitation
    {
        return $this->held($this->entityManager->createQueryBuilder()
            ->select('i')->from(Invitation::class, 'i')
            ->where('i.id = :id')->setParameter('id', $id, 'uuid'));
    }

    public function lockedOfTokenHash(string $tokenHash): ?Invitation
    {
        return $this->held($this->entityManager->createQueryBuilder()
            ->select('i')->from(Invitation::class, 'i')
            ->where('i.tokenHash = :hash')->setParameter('hash', $tokenHash));
    }

    public function lockedPendingFor(Uuid $companyId, string $email): ?Invitation
    {
        // An address with no open invitation has no row to hold: two people inviting it at once would each find none and
        // each write one, two links for one address that nothing could read again as the one open invitation.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ['invitation:'.$companyId->toRfc4122().':'.$email],
        )->free();

        return $this->held($this->entityManager->createQueryBuilder()
            ->select('i')->from(Invitation::class, 'i')
            ->where('i.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('i.email = :email')->setParameter('email', $email)
            ->andWhere('i.acceptedAt IS NULL'));
    }

    private function held(QueryBuilder $one): ?Invitation
    {
        $invitation = $one->getQuery()
            // SELECT … FOR UPDATE, which Doctrine refuses outside a transaction; the refresh hint replaces whatever an
            // earlier read of the row in this request left in memory with what the lock just read.
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invitation instanceof Invitation ? $invitation : null;
    }

    public function openOfCompany(Uuid $companyId, \DateTimeImmutable $now): array
    {
        /** @var list<Invitation> $open */
        $open = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.acceptedAt IS NULL')
            ->andWhere('i.expiresAt >= :now')
            ->orderBy('i.createdAt', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();

        return $open;
    }

    public function unusedOfCompany(Uuid $companyId, \DateTimeImmutable $expiredSince): array
    {
        /** @var list<Invitation> $unused */
        $unused = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.acceptedAt IS NULL')
            ->andWhere('i.expiresAt >= :since')
            ->orderBy('i.createdAt', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('since', $expiredSince, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();

        return $unused;
    }

    public function unusedOfCompanies(array $companyIds, \DateTimeImmutable $expiredSince): array
    {
        if ([] === $companyIds) {
            return [];
        }
        /** @var list<Invitation> $unused */
        $unused = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('i.company IN (:companies)')
            ->andWhere('i.acceptedAt IS NULL')
            ->andWhere('i.expiresAt >= :since')
            ->orderBy('i.createdAt', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setParameter('companies', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $companyIds), ArrayParameterType::STRING)
            ->setParameter('since', $expiredSince, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();

        return $unused;
    }

    public function runOutUntold(\DateTimeImmutable $now, int $limit, int $past = 0): array
    {
        /** @var list<Invitation> $runOut */
        $runOut = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('i.acceptedAt IS NULL')
            ->andWhere('i.runOutToldAt IS NULL')
            ->andWhere('i.expiresAt < :now')
            ->orderBy('i.expiresAt', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setFirstResult($past)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $runOut;
    }

    public function save(Invitation $invitation): void
    {
        $this->entityManager->persist($invitation);
        $this->entityManager->flush();
    }

    public function remove(Invitation $invitation): void
    {
        $this->entityManager->remove($invitation);
        $this->entityManager->flush();
    }
}
