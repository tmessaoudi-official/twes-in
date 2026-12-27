<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

use App\Identity\Application\Account\Email\MailEmailChangeCode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class EmailChangeToMailHandler
{
    public function __construct(private MailEmailChangeCode $mail)
    {
    }

    public function __invoke(EmailChangeToMail $message): void
    {
        $this->mail->handle(Uuid::fromString($message->changeId));
    }
}
