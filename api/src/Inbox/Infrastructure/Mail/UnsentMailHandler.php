<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Mail;

use App\Inbox\Application\Unsent\TellOperatorsOfUnsentMail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class UnsentMailHandler
{
    public function __construct(private TellOperatorsOfUnsentMail $operators)
    {
    }

    public function __invoke(UnsentMail $unsent): void
    {
        $this->operators->tell(Uuid::fromString($unsent->accountId), $unsent->mail);
    }
}
