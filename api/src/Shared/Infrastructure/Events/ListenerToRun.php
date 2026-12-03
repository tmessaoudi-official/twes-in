<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Events;

use App\Shared\Domain\Event\DomainEvent;

/**
 * One listener a domain event still has to run, written to the `events` transport with the change that raised the event
 * (OutboxDomainEvents) and run by the worker (RunListener). One message per listener, so a listener that fails is
 * retried alone and the others are not run again.
 */
final readonly class ListenerToRun
{
    public function __construct(public DomainEvent $event, public string $listener)
    {
    }
}
