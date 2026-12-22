<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

use App\Identity\Application\Account\AccountDeletionMails;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** Queues the mails on the Doctrine transport, which writes them in the change's own transaction (the outbox). */
#[AsAlias(AccountDeletionMails::class)]
final readonly class MessengerAccountDeletionMails implements AccountDeletionMails
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function queue(Uuid $userId, int $days, \DateTimeImmutable $finalAt): void
    {
        $this->bus->dispatch(new AccountDeletionToMail($userId->toRfc4122(), $days, $finalAt->format(\DATE_ATOM)));
    }

    public function queueKept(Uuid $userId, array $companies): void
    {
        $this->bus->dispatch(new AccountDeletionKeptToMail($userId->toRfc4122(), $companies));
    }
}
