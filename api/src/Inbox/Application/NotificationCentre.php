<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

use App\Inbox\Domain\Repository\InboxRepository;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/** What the bell shows and what reading does. Every call is scoped to the recipient: there is no other way in. */
final readonly class NotificationCentre
{
    /** What a person's other tabs and devices hear once something of theirs was read: their count moved. */
    public const string KIND = 'inbox_item';

    public function __construct(
        private InboxRepository $inbox,
        private ClockInterface $clock,
        private Transactions $transactions,
        private LiveChanges $changes,
        #[Autowire(param: 'app.inbox.page_size')]
        private int $pageSize,
    ) {
        if ($pageSize < 1) {
            throw new \InvalidArgumentException(\sprintf('The notification page size must be at least 1, %d given.', $pageSize));
        }
    }

    /** @param list<Uuid> $outside companies this sign-in has not proved itself for yet, whose notifications wait */
    public function latest(Uuid $recipientId, array $outside = []): InboxPage
    {
        return new InboxPage(
            $this->inbox->latestFor($recipientId, $this->pageSize, $outside),
            $this->inbox->unreadCountFor($recipientId, $outside),
        );
    }

    /**
     * @param list<Uuid> $outside
     *
     * @return array<string, int> company id => unread notifications about it, for the company switcher
     */
    public function unreadByCompany(Uuid $recipientId, array $outside = []): array
    {
        return $this->inbox->unreadByCompanyFor($recipientId, $outside);
    }

    /**
     * @param list<Uuid> $outside
     *
     * @throws InboxItemNotFound when the item does not exist, belongs to somebody else or waits for a proof, which look the same
     */
    public function markRead(Uuid $recipientId, Uuid $itemId, array $outside = []): void
    {
        $item = $this->inbox->ofRecipient($recipientId, $itemId, $outside) ?? throw new InboxItemNotFound();

        if ($item->isRead()) {
            return;
        }
        $this->transactions->run(function () use ($recipientId, $item): void {
            $item->markRead($this->clock->now());
            $this->inbox->save($item);
            $this->changes->stage(new LiveChange(self::KIND, $item->getId(), self::KIND.'.read', null, null, forUserId: $recipientId));
        });
    }

    /** @param list<Uuid> $outside */
    public function markAllRead(Uuid $recipientId, array $outside = []): void
    {
        $this->transactions->run(function () use ($recipientId, $outside): void {
            if ($this->inbox->markAllReadFor($recipientId, $this->clock->now(), $outside) > 0) {
                $this->changes->stage(new LiveChange(self::KIND, null, self::KIND.'.all_read', null, null, forUserId: $recipientId));
            }
        });
    }
}
