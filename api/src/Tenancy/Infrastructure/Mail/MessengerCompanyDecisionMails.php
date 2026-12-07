<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Mail;

use App\Tenancy\Application\Approval\CompanyDecision;
use App\Tenancy\Application\Approval\CompanyDecisionMails;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** Queues the mail on the Doctrine transport, which writes it in the decision's own transaction (the outbox). */
#[AsAlias(CompanyDecisionMails::class)]
final readonly class MessengerCompanyDecisionMails implements CompanyDecisionMails
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function queue(Uuid $companyId, Uuid $ownerId, CompanyDecision $decision, ?string $reason): void
    {
        $this->bus->dispatch(new CompanyDecisionToMail($companyId->toRfc4122(), $ownerId->toRfc4122(), $decision->value, $reason));
    }
}
