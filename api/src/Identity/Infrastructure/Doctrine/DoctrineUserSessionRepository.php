<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Doctrine;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserSession;
use App\Identity\Domain\Repository\UserSessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineUserSessionRepository implements UserSessionRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofSessionId(string $sessionId): ?UserSession
    {
        return $this->entityManager->getRepository(UserSession::class)->findOneBy(['sessionHash' => UserSession::hashOf($sessionId)]);
    }

    public function ofId(Uuid $id): ?UserSession
    {
        return $this->entityManager->find(UserSession::class, $id);
    }

    public function seenSince(User $user, \DateTimeImmutable $since): array
    {
        // One account holds a handful of sessions, since the ones past the absolute limit are forgotten as new ones arrive.
        $sessions = $this->entityManager->getRepository(UserSession::class)->findBy(['user' => $user], ['lastSeenAt' => 'DESC', 'id' => 'ASC']);

        return array_values(array_filter($sessions, static fn (UserSession $session): bool => $session->getLastSeenAt() > $since));
    }

    public function removeOlderThan(User $user, \DateTimeImmutable $before): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(UserSession::class, 's')
            ->where('s.user = :user')->andWhere('s.lastSeenAt < :before')
            ->setParameter('user', $user->getId(), 'uuid')->setParameter('before', $before)
            ->getQuery()->execute();
    }

    public function revokeEveryOf(User $user, \DateTimeImmutable $now): void
    {
        foreach ($this->entityManager->getRepository(UserSession::class)->findBy(['user' => $user, 'revokedAt' => null]) as $session) {
            $session->revoke($now);
        }
        $this->entityManager->flush();
    }

    public function recordOnce(UserSession $session): ?UserSession
    {
        // The insert gives way in the database rather than being persisted: a flush refused by the unique hash closes
        // the entity manager, and a page's read was then refused for a row nobody asked it to write.
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO user_session (id, user_id, session_hash, device, address, created_at, last_seen_at, companies)
                VALUES (:id, :user, :hash, :device, :address, :created, :seen, :companies)
             ON CONFLICT (session_hash) DO NOTHING',
            [
                'id' => $session->getId()->toRfc4122(),
                'user' => $session->getUser()->getId()->toRfc4122(),
                'hash' => $session->getSessionHash(),
                'device' => $session->getDevice(),
                'address' => $session->getAddress(),
                'created' => $session->getCreatedAt(),
                'seen' => $session->getLastSeenAt(),
                'companies' => $session->getCompanies(),
            ],
            ['created' => Types::DATETIME_IMMUTABLE, 'seen' => Types::DATETIME_IMMUTABLE, 'companies' => Types::JSON],
        );

        return $this->entityManager->getRepository(UserSession::class)->findOneBy(['sessionHash' => $session->getSessionHash()]);
    }

    public function enter(UserSession $session, array $companyIds): void
    {
        // Added to the row as it stands rather than written from the record read: two tabs entering a company each at the
        // same moment would otherwise leave only the later one's, and the other's owner could not see or end the session.
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE user_session SET companies = companies || (
                    SELECT COALESCE(jsonb_agg(company), '[]') FROM jsonb_array_elements(CAST(:entered AS jsonb)) AS company
                     WHERE NOT companies @> jsonb_build_array(company))
              WHERE id = :id AND revoked_at IS NULL",
            ['id' => $session->getId()->toRfc4122(), 'entered' => \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $companyIds)],
            ['entered' => Types::JSON],
        );
        $this->entityManager->refresh($session);
    }

    public function save(UserSession $session): void
    {
        $this->entityManager->persist($session);
        $this->entityManager->flush();
    }
}
