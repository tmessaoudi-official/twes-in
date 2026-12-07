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
final readonly class PaymentDecidedToMailHandler
{
    public function __construct(private MailPayments $mail)
    {
    }

    public function __invoke(PaymentDecidedToMail $message): void
    {
        $paidThrough = null;
        if (null !== $message->paidThrough) {
            // day-parse: an ATOM moment MessengerPaymentMails wrote itself with format(), never one a person typed
            $paidThrough = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $message->paidThrough);
            if (false === $paidThrough) {
                throw new \UnexpectedValueException(\sprintf('A decision mail was queued with an unreadable moment, "%s".', $message->paidThrough));
            }
        }
        $this->mail->decided(Uuid::fromString($message->declarationId), Uuid::fromString($message->ownerId), $paidThrough);
    }
}
