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
final readonly class AccountDeletionKeptToMailHandler
{
    public function __construct(private MailAccountDeletion $mail)
    {
    }

    public function __invoke(AccountDeletionKeptToMail $message): void
    {
        $this->mail->kept(Uuid::fromString($message->userId), $message->companies);
    }
}
