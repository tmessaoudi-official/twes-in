<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Doctrine;

use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineEmailChangeRepository implements EmailChangeRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofId(Uuid $id): ?EmailChange
    {
        return $this->entityManager->find(EmailChange::class, $id);
    }

    public function ofAccount(Uuid $userId): ?EmailChange
    {
        $change = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(EmailChange::class, 'c')
            ->where('c.user = :user')
            ->setParameter('user', $userId, 'uuid')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $change instanceof EmailChange ? $change : null;
    }

    public function save(EmailChange $change): void
    {
        $this->entityManager->persist($change);
        $this->entityManager->flush();
    }

    public function remove(EmailChange $change): void
    {
        $this->entityManager->remove($change);
        $this->entityManager->flush();
    }

    public function removeExpiredBefore(\DateTimeImmutable $moment): int
    {
        $removed = $this->entityManager->createQueryBuilder()
            ->delete(EmailChange::class, 'c')
            ->where('c.expiresAt < :moment')
            ->setParameter('moment', $moment, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();

        return Rows::int($removed);
    }
}
