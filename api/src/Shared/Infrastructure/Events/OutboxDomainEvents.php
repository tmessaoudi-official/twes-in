<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Events;

use App\Shared\Application\DomainEvents;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Infrastructure\Doctrine\CommittedWork;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Domain events through the outbox (docs/SPEC.md § 7, 2026-11-15 23:06): each listener an event has is written as a
 * message to the `events` transport, which is the application's own database connection, so a publish made inside the
 * change's transaction is stored with the change or not at all, and the worker runs it once the change is committed. An
 * effect made after a commit, outside it, was lost to a crash between the two with nothing to tell. A publish outside
 * any unit of work is refused: it would be stored on its own, after the change or without it.
 */
final readonly class OutboxDomainEvents implements DomainEvents
{
    public function __construct(#[Autowire(service: 'event_dispatcher')] private EventDispatcherInterface $dispatcher, private MessageBusInterface $bus, private CommittedWork $units)
    {
    }

    public function publish(DomainEvent ...$events): void
    {
        if ([] !== $events && !$this->units->open()) {
            throw new \LogicException(\sprintf('%s is published inside the transaction of the change that raised it (Transactions::run), so the two are stored together.', $events[0]::class));
        }
        foreach ($events as $event) {
            foreach ($this->dispatcher->getListeners($event::class) as $listener) {
                $this->bus->dispatch(new ListenerToRun($event, ListenerNames::of($listener)));
            }
        }
    }
}
