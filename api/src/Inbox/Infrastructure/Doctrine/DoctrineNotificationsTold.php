<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Doctrine;

use App\Shared\Application\Telling\NotificationsTold;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** The notification centre's rows are who was told what: each reader has one per notice, read or not. */
final readonly class DoctrineNotificationsTold implements NotificationsTold
{
    public function __construct(private Connection $connection)
    {
    }

    public function toldOf(string $type, ?Uuid $companyId, array $about, bool $unread = false): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT recipient_id FROM inbox_item
              WHERE company_id IS NOT DISTINCT FROM CAST(:company AS UUID) AND type = :type AND CAST(payload AS JSONB) @> CAST(:about AS JSONB)
                '.($unread ? 'AND read_at IS NULL' : '').'
              ORDER BY recipient_id',
            ['company' => $companyId?->toRfc4122(), 'type' => $type, 'about' => json_encode($about, \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT)],
        );

        return \array_map(static fn (mixed $id): Uuid => Uuid::fromString(\is_string($id) ? $id : throw new \LogicException('A notification has a recipient.')), $ids);
    }
}
