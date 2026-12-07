<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

use App\Identity\Application\Account\MailAccountDeletion;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class AccountDeletionToMailHandler
{
    public function __construct(private MailAccountDeletion $mail)
    {
    }

    public function __invoke(AccountDeletionToMail $message): void
    {
        // day-parse: an ATOM moment MessengerAccountDeletionMails wrote itself with format(), never one a person typed
        $finalAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $message->finalAt);
        if (false === $finalAt) {
            throw new \UnexpectedValueException(\sprintf('A deletion mail was queued with an unreadable moment, "%s".', $message->finalAt));
        }
        $this->mail->handle(Uuid::fromString($message->userId), $message->days, $finalAt);
    }
}
