<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

use App\Identity\Application\Account\Email\EmailChangeCodes;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** Queues the code on the Doctrine transport, which writes it in the change's own transaction (the outbox). */
final readonly class MessengerEmailChangeCodes implements EmailChangeCodes
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function queue(Uuid $changeId): void
    {
        $this->bus->dispatch(new EmailChangeToMail($changeId->toRfc4122()));
    }
}
