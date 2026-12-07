<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Mail;

use App\Licensing\Application\PaymentMails;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** Queues each mail on the Doctrine transport, which writes it in the declaration's or decision's transaction. */
#[AsAlias(PaymentMails::class)]
final readonly class MessengerPaymentMails implements PaymentMails
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function declared(Uuid $declarationId, Uuid $operatorId): void
    {
        $this->bus->dispatch(new PaymentDeclaredToMail($declarationId->toRfc4122(), $operatorId->toRfc4122()));
    }

    public function decided(Uuid $declarationId, Uuid $ownerId, ?\DateTimeImmutable $paidThrough): void
    {
        $this->bus->dispatch(new PaymentDecidedToMail($declarationId->toRfc4122(), $ownerId->toRfc4122(), $paidThrough?->format(\DATE_ATOM)));
    }
}
