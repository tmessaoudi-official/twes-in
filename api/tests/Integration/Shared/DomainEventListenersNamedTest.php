<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Infrastructure\Events\ListenerNames;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Finder\Finder;

/**
 * The outbox names each listener by its service's class and method, which the worker finds again among the event's
 * listeners (RunListener). Every listener of every domain event in the application is read from the container itself,
 * whatever attribute or tag registered it, never from a search of the source, which saw only one way of writing it: each
 * has such a name, and no two listeners of one event share it, or the worker would run the wrong one.
 */
final class DomainEventListenersNamedTest extends KernelTestCase
{
    /** The listeners counted on 2026-12-02: losing an event class or a listener reds, as a new one raises the floor. */
    private const int FLOOR = 7;

    public function testEveryListenerOfEveryDomainEventHasANameTheWorkerFindsAgain(): void
    {
        self::bootKernel();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $events = self::domainEvents();
        self::assertGreaterThanOrEqual(4, \count($events), 'the domain events are found');
        $named = [];
        foreach ($events as $event) {
            $names = \array_map(ListenerNames::of(...), $dispatcher->getListeners($event));
            self::assertSame($names, array_values(array_unique($names)), $event.'\'s listeners each have a name of their own');
            foreach ($names as $name) {
                [$class, $method] = explode('::', $name);
                self::assertTrue(method_exists($class, $method), $name.' is a method the worker can call');
                $named[] = $name;
            }
        }

        self::assertGreaterThanOrEqual(self::FLOOR, \count($named), implode(', ', $named));
    }

    /** @return list<class-string<DomainEvent>> */
    private static function domainEvents(): array
    {
        $src = \dirname(__DIR__, 3).'/src';
        $events = [];
        foreach ((new Finder())->files()->in($src)->name('*.php')->contains('implements DomainEvent') as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (class_exists($class) && is_subclass_of($class, DomainEvent::class)) {
                $events[] = $class;
            }
        }
        sort($events);

        return $events;
    }
}
