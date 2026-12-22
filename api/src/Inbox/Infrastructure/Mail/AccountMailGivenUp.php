<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Mail;

use App\Shared\Application\Telling\MailsAnAccount;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A mail to an account the worker gave up sending, after its retries, is told to the operators; the mail itself waits in
 * the failed transport for `messenger:failed:retry`. A failure the worker will try again tells nobody.
 *
 * Queued as a message of its own rather than told here: a handler that failed on the database leaves its entity manager
 * closed, and a flush through it would lose the notice without a word. It listens after Messenger has put the mail in
 * the failed transport (SendFailedMessageToFailureTransportListener, at -100), so a fault here never costs it its place.
 */
#[AsEventListener(priority: -200)]
final readonly class AccountMailGivenUp
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$message instanceof MailsAnAccount) {
            return;
        }
        $this->bus->dispatch(new UnsentMail($message->mailedAccount(), $message->accountMail()));
    }
}
