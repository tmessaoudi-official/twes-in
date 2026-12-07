<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Mail;

use App\Licensing\Application\MailPayments;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class PaymentDeclaredToMailHandler
{
    public function __construct(private MailPayments $mail)
    {
    }

    public function __invoke(PaymentDeclaredToMail $message): void
    {
        $this->mail->declared(Uuid::fromString($message->declarationId), Uuid::fromString($message->operatorId));
    }
}
