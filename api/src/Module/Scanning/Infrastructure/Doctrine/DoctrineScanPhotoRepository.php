<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Scanning\Infrastructure\Doctrine;

use App\Module\Scanning\Domain\Model\ScanPhoto;
use App\Module\Scanning\Domain\Repository\ScanPhotoRepository;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineScanPhotoRepository implements ScanPhotoRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function saveWhileFewerThan(ScanPhoto $photo, int $held, \DateTimeImmutable $since): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($photo, $held, $since): bool {
            // SELECT … FOR UPDATE on the pairing: a second photo sent at the same moment waits here, then counts this one.
            $this->entityManager->lock($photo->getPairing(), LockMode::PESSIMISTIC_WRITE);
            $waiting = (int) $this->entityManager->createQueryBuilder()
                ->select('COUNT(p.id)')
                ->from(ScanPhoto::class, 'p')
                ->where('IDENTITY(p.pairing) = :pairing')
                ->andWhere('p.createdAt > :since')
                ->andWhere('p.takenAt IS NULL')
                ->setParameter('pairing', $photo->getPairing()->getId(), 'uuid')
                ->setParameter('since', $since, 'datetime_immutable')
                ->getQuery()
                ->getSingleScalarResult();
            if ($waiting >= $held) {
                return false;
            }
            $this->entityManager->persist($photo);
            $this->entityManager->flush();

            return true;
        });
    }

    public function ofPairing(Uuid $pairingId, Uuid $photoId): ?ScanPhoto
    {
        $photo = $this->entityManager->find(ScanPhoto::class, $photoId);

        return null !== $photo && $photo->getPairing()->getId()->equals($pairingId) ? $photo : null;
    }

    public function taken(ScanPhoto $photo, \DateTimeImmutable $now): void
    {
        // Written apart from the entity, whose bytes, read since, a flush would write back whole.
        $first = $this->entityManager->createQueryBuilder()
            ->update(ScanPhoto::class, 'p')
            ->set('p.takenAt', ':now')
            ->where('p.id = :photo')
            ->andWhere('p.takenAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('photo', $photo->getId(), 'uuid')
            ->getQuery()
            ->execute();
        if (1 === Rows::int($first)) {
            $this->entityManager->detach($photo);

            return;
        }
        $this->entityManager->remove($photo);
        $this->entityManager->flush();
    }

    public function removeSentBefore(\DateTimeImmutable $moment): int
    {
        $cleared = $this->entityManager->createQueryBuilder()
            ->delete(ScanPhoto::class, 'p')
            ->where('p.createdAt < :moment')
            ->setParameter('moment', $moment, 'datetime_immutable')
            ->getQuery()
            ->execute();

        return Rows::int($cleared);
    }
}
