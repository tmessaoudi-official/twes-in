<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Messenger\ConsumerLogsBeforeItHears;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A stop signal that lands while the consumer's first log record is being loaded runs the signal handler, which logs
 * too, inside that load: the record's class is not declared yet, and the consumer dies with exit 1 instead of leaving
 * as a stopped worker. Writing one record through the worker's own logger when the consumer starts, before it builds
 * its worker, loads that path before any signal can reach it.
 */
final class ConsumerLogsBeforeItHearsTest extends KernelTestCase
{
    public function testTheConsumerWritesThroughTheWorkersLoggerBeforeItBuildsItsWorker(): void
    {
        $handler = new TestHandler();
        $listener = new ConsumerLogsBeforeItHears(new Logger('messenger', [$handler]));

        $listener(new ConsoleCommandEvent(new Command('messenger:consume'), new ArrayInput([]), new NullOutput()));

        self::assertTrue($handler->hasRecordThatContains('consumer is starting', Level::Debug), 'the consumer wrote its first record before its worker exists');
    }

    public function testAnotherCommandWritesNothing(): void
    {
        $handler = new TestHandler();
        $listener = new ConsumerLogsBeforeItHears(new Logger('messenger', [$handler]));

        $listener(new ConsoleCommandEvent(new Command('cache:clear'), new ArrayInput([]), new NullOutput()));

        self::assertSame([], $handler->getRecords(), 'only the consumer writes it');
    }

    public function testItListensOnEveryCommandStartWithTheWorkersLogger(): void
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listening = null;
        foreach ($dispatcher->getListeners(ConsoleEvents::COMMAND) as $candidate) {
            $object = \is_array($candidate) ? $candidate[0] : $candidate;
            if ($object instanceof ConsumerLogsBeforeItHears) {
                $listening = $object;
            }
        }
        self::assertNotNull($listening, 'the listener hears a command start');

        $logger = (new \ReflectionProperty(ConsumerLogsBeforeItHears::class, 'logger'))->getValue($listening);
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame('messenger', $logger->getName(), 'it writes through the logger the worker and its signal handler use');
    }
}
