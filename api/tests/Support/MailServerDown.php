<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * The mail server as a case plans it: refusing every mail while it is down, as an SMTP server that cannot be reached
 * makes Symfony's mailer throw, then sending through the real mailer once it is back.
 */
final class MailServerDown implements MailerInterface
{
    public bool $down = true;

    /** How many mails it refused while down. */
    public int $refused = 0;

    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if ($this->down) {
            ++$this->refused;

            throw new TransportException('Connection could not be established with host "smtp:25".');
        }
        $this->mailer->send($message, $envelope);
    }
}
