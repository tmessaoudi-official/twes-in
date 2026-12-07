<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Mail;

use App\Tenancy\Application\Approval\CompanyDecision;
use App\Tenancy\Application\Approval\MailCompanyDecision;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class CompanyDecisionToMailHandler
{
    public function __construct(private MailCompanyDecision $mail)
    {
    }

    public function __invoke(CompanyDecisionToMail $message): void
    {
        $this->mail->handle(Uuid::fromString($message->companyId), Uuid::fromString($message->ownerId), CompanyDecision::from($message->decision), $message->reason);
    }
}
