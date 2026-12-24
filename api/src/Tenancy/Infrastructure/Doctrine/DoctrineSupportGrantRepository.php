<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Doctrine;

use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineSupportGrantRepository implements SupportGrantRepository
{
    private const string LIVE = 'g.endedAt IS NULL AND g.startsAt <= :now AND g.endsAt > :now';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function liveIn(Uuid $companyId, \DateTimeImmutable $now): ?SupportGrant
    {
        return $this->liveOf($companyId, $now, 1)[0] ?? null;
    }

    public function allLiveIn(Uuid $companyId, \DateTimeImmutable $now): array
    {
        return $this->liveOf($companyId, $now, null);
    }

    /** @return list<SupportGrant> */
    private function liveOf(Uuid $companyId, \DateTimeImmutable $now, ?int $limit): array
    {
        /** @var list<SupportGrant> $live */
        $live = $this->entityManager->createQuery('SELECT g FROM '.SupportGrant::class.' g WHERE g.company = :company AND '.self::LIVE.' ORDER BY g.endsAt DESC, g.id DESC')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setMaxResults($limit)
            ->getResult();

        return $live;
    }

    public function liveAt(\DateTimeImmutable $now, int $limit, Uuid $reader): array
    {
        /** @var list<SupportGrant> $live */
        $live = $this->entityManager->createQuery('SELECT g, c FROM '.SupportGrant::class.' g JOIN g.company c WHERE '.self::LIVE.' AND (g.operatorNamed = false OR g.operator = :reader) ORDER BY c.name ASC, c.id ASC')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('reader', $reader, 'uuid')
            ->setMaxResults($limit)
            ->getResult();

        return $live;
    }

    public function endedByTheInstallationUntold(): array
    {
        // A deleted account leaves its grants' ended_by_id empty too: the journal alone says the installation did it.
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT g.id
                  FROM support_grant g
                 WHERE g.ended_at IS NOT NULL AND g.end_told_at IS NULL AND g.ended_by_id IS NULL
                   AND EXISTS (SELECT 1 FROM audit_log a
                                WHERE a.entity_type = :type AND a.entity_id = g.id AND a.action = :ended AND a.actor_user_id IS NULL)
                 ORDER BY g.id
                   FOR UPDATE OF g
                SQL,
            ['type' => ManageSupportAccess::ENTITY_TYPE, 'ended' => ManageSupportAccess::ENDED],
        );

        return $this->entityManager->getRepository(SupportGrant::class)->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    public function save(SupportGrant $grant): void
    {
        $this->entityManager->persist($grant);
        $this->entityManager->flush();
    }
}
