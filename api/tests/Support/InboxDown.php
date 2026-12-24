<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Inbox\Domain\Model\InboxItem;
use App\Inbox\Domain\Repository\InboxRepository;
use Symfony\Component\Uid\Uuid;

/**
 * The notification centre's table as a case plans it: refusing every new notification, as a database write that fails
 * does, while reading through the real one.
 */
final readonly class InboxDown implements InboxRepository
{
    public function __construct(private InboxRepository $inbox)
    {
    }

    public function add(InboxItem ...$items): void
    {
        throw new \RuntimeException('The inbox cannot be written.');
    }

    public function latestFor(Uuid $recipientId, int $limit, array $outside = []): array
    {
        return $this->inbox->latestFor($recipientId, $limit, $outside);
    }

    public function unreadCountFor(Uuid $recipientId, array $outside = []): int
    {
        return $this->inbox->unreadCountFor($recipientId, $outside);
    }

    public function unreadByCompanyFor(Uuid $recipientId, array $outside = []): array
    {
        return $this->inbox->unreadByCompanyFor($recipientId, $outside);
    }

    public function ofRecipient(Uuid $recipientId, Uuid $itemId, array $outside = []): ?InboxItem
    {
        return $this->inbox->ofRecipient($recipientId, $itemId, $outside);
    }

    public function markAllReadFor(Uuid $recipientId, \DateTimeImmutable $at, array $outside = []): int
    {
        return $this->inbox->markAllReadFor($recipientId, $at, $outside);
    }

    public function save(InboxItem $item): void
    {
        $this->inbox->save($item);
    }
}
