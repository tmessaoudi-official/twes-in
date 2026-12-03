<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Events;

use Symfony\Component\EventDispatcher\Debug\WrappedListener;

/**
 * The name a domain event's listener goes by in the outbox: its service's class and method, which the worker finds again
 * among the event's listeners. A listener is a method of a service (`#[AsEventListener]`), one instance per container, so
 * its class and method name it; a closure has no name that outlives the request and is refused.
 */
final class ListenerNames
{
    public static function of(callable $listener): string
    {
        // The profiler wraps listeners while it traces a dispatch (development only).
        if ($listener instanceof WrappedListener) {
            $listener = $listener->getWrappedListener();
        }
        if (\is_array($listener) && \is_object($listener[0]) && \is_string($listener[1])) {
            return $listener[0]::class.'::'.$listener[1];
        }
        if (\is_object($listener) && !$listener instanceof \Closure) {
            return $listener::class.'::__invoke';
        }

        throw new \LogicException(\sprintf('A domain event\'s listener is a method of a service, so the worker can find it again; %s given.', get_debug_type($listener)));
    }
}
