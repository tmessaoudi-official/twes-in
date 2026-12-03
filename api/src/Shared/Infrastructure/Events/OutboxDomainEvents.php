<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Events;

use App\Shared\Application\DomainEvents;
use App\Shared\Domain\Event\DomainEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Domain events through the outbox (docs/SPEC.md § 7, 2026-11-15 23:06): each listener an event has is written as a
 * message to the `events` transport, which is the application's own database connection, so a publish made inside the
 * change's transaction is stored with the change or not at all, and the worker runs it once the change is committed. An
 * effect made after a commit, outside it, was lost to a crash between the two with nothing to tell.
 */
final readonly class OutboxDomainEvents implements DomainEvents
{
    public function __construct(#[Autowire(service: 'event_dispatcher')] private EventDispatcherInterface $dispatcher, private MessageBusInterface $bus)
    {
    }

    public function publish(DomainEvent ...$events): void
    {
        foreach ($events as $event) {
            foreach ($this->dispatcher->getListeners($event::class) as $listener) {
                $this->bus->dispatch(new ListenerToRun($event, ListenerNames::of($listener)));
            }
        }
    }
}
