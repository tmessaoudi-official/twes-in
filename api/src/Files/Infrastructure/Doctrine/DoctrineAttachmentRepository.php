<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Doctrine;

use App\Files\Domain\Model\Attachment;
use App\Files\Domain\Repository\AttachmentRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAttachmentRepository implements AttachmentRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofEntity(Uuid $companyId, string $entityType, Uuid $entityId): array
    {
        /** @var list<Attachment> $attachments */
        $attachments = $this->entityManager->getRepository(Attachment::class)->findBy(
            ['company' => $companyId, 'entityType' => $entityType, 'entityId' => $entityId, 'removedAt' => null],
            ['createdAt' => 'ASC', 'id' => 'ASC'],
        );

        return $attachments;
    }

    public function ofEntityWithRemoved(Uuid $companyId, string $entityType, Uuid $entityId): array
    {
        /** @var list<Attachment> $attachments */
        $attachments = $this->entityManager->getRepository(Attachment::class)->findBy(
            ['company' => $companyId, 'entityType' => $entityType, 'entityId' => $entityId],
            ['createdAt' => 'ASC', 'id' => 'ASC'],
        );

        return $attachments;
    }

    public function stillUndoable(Uuid $companyId, string $entityType, \DateTimeImmutable $now, \DateInterval $window): array
    {
        /** @var list<Attachment> $attachments */
        $attachments = $this->entityManager->createQueryBuilder()
            ->select('a')->from(Attachment::class, 'a')
            ->where('a.company = :company')->andWhere('a.entityType = :type')->andWhere('a.removedAt IS NOT NULL')
            ->andWhere('a.undoableUntil >= :now OR (a.undoableUntil IS NULL AND a.removedAt >= :since)')
            ->orderBy('a.removedAt', \SortDirection::Descending)->addOrderBy('a.id', \SortDirection::Descending)
            ->setParameter('company', $companyId, 'uuid')->setParameter('type', $entityType)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)->setParameter('since', $now->sub($window), Types::DATETIME_IMMUTABLE)
            ->getQuery()->getResult();

        return $attachments;
    }

    public function countsOfEntities(Uuid $companyId, string $entityType, array $entityIds): array
    {
        $counts = array_fill_keys(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $entityIds), 0);
        if ([] === $counts) {
            return [];
        }
        /** @var list<array{entityId: Uuid, attached: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('a.entityId', 'COUNT(a.id) AS attached')->from(Attachment::class, 'a')
            ->where('a.company = :company')->andWhere('a.entityType = :type')->andWhere('a.entityId IN (:ids)')
            ->andWhere('a.removedAt IS NULL')
            ->groupBy('a.entityId')
            ->setParameter('company', $companyId, 'uuid')->setParameter('type', $entityType)
            ->setParameter('ids', array_keys($counts), ArrayParameterType::STRING)
            ->getQuery()->getResult();
        foreach ($rows as $row) {
            $counts[$row['entityId']->toRfc4122()] = (int) $row['attached'];
        }

        return $counts;
    }

    public function fileIdsOfEntities(string $entityType, array $entityIds): array
    {
        if ([] === $entityIds) {
            return [];
        }
        /** @var list<array{entityId: Uuid, fileId: string|Uuid}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('a.entityId', 'IDENTITY(a.file) AS fileId')->from(Attachment::class, 'a')
            ->where('a.entityType = :type')->andWhere('a.entityId IN (:ids)')->andWhere('a.removedAt IS NULL')
            ->orderBy('a.createdAt', \SortDirection::Descending)->addOrderBy('a.id', \SortDirection::Descending)
            ->setParameter('type', $entityType)
            ->setParameter('ids', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $entityIds), ArrayParameterType::STRING)
            ->getQuery()->getResult();
        $files = [];
        foreach ($rows as $row) {
            // Newest first: the last write per subject is the oldest one, as ofEntity() orders them.
            $files[$row['entityId']->toRfc4122()] = (string) $row['fileId'];
        }

        return $files;
    }

    public function save(Attachment $attachment): void
    {
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();
    }
}
