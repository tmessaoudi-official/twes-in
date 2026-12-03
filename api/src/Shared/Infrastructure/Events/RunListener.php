<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Events;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Runs, in the worker, the one listener a message names, among the listeners its event has now. What the listener throws
 * goes to Messenger, which tries it again and, at the last failure, keeps it on the failed transport to be looked at. A
 * message naming a listener the event no longer has (a release renamed or removed it) cannot succeed by waiting: it goes
 * to the failed transport at once, never acknowledged as done.
 */
#[AsMessageHandler]
final readonly class RunListener
{
    public function __construct(#[Autowire(service: 'event_dispatcher')] private EventDispatcherInterface $dispatcher)
    {
    }

    public function __invoke(ListenerToRun $message): void
    {
        $name = $message->event::class;
        foreach ($this->dispatcher->getListeners($name) as $listener) {
            if (ListenerNames::of($listener) === $message->listener) {
                $listener($message->event, $name, $this->dispatcher);

                return;
            }
        }

        throw new UnrecoverableMessageHandlingException(\sprintf('%s is no listener of %s any more.', $message->listener, $name));
    }
}
