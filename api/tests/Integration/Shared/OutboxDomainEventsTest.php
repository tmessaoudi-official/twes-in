<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Events\ListenerNames;
use App\Shared\Infrastructure\Events\ListenerToRun;
use App\Shared\Infrastructure\Events\OutboxDomainEvents;
use App\Shared\Infrastructure\Events\RunListener;
use App\Tests\Support\Events\RecordingListener;
use App\Tests\Support\Events\SomethingHappened;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * The outbox (docs/SPEC.md § 7, 2026-11-15 23:06): what a change's events must still cause is written to the `events`
 * transport, one message for each listener, by the same connection and in the same transaction as the change, so a
 * crash after the commit loses nothing and a rollback leaves nothing to run. The worker then runs each listener on its
 * own, so one that fails is retried without running the others again. These cases read the table itself, never the
 * tests' hand-over, which would hide where the rows were written.
 */
final class OutboxDomainEventsTest extends KernelTestCase
{
    public function testEachListenerOfAnEventIsWrittenInsideTheChangesTransaction(): void
    {
        [$outbox, $first, $second] = $this->outboxWithTwoListeners();
        $transactions = static::getContainer()->get(Transactions::class);

        $transactions->run(function () use ($outbox): void {
            $outbox->publish(new SomethingHappened('kept'));
            self::assertSame(2, $this->queued(), 'written by the change\'s own connection, before its commit');
        });

        self::assertSame(2, $this->queued());
        self::assertSame([], $first->heard, 'nothing runs in the request');
        self::assertSame([], $second->heard);
    }

    public function testARolledBackChangeLeavesNothingToRun(): void
    {
        [$outbox] = $this->outboxWithTwoListeners();
        $transactions = static::getContainer()->get(Transactions::class);

        try {
            $transactions->run(static function () use ($outbox): never {
                $outbox->publish(new SomethingHappened('refused'));
                throw new \DomainException('refused');
            });
        } catch (\DomainException) {
            // the refusal is the point
        }

        self::assertSame(0, $this->queued());
    }

    public function testEachMessageRunsTheOneListenerItNamesOnce(): void
    {
        [$outbox, $first, $second] = $this->outboxWithTwoListeners();
        $outbox->publish(new SomethingHappened('both'));

        $receiver = static::getContainer()->get('messenger.transport.events');
        self::assertInstanceOf(ReceiverInterface::class, $receiver);
        $run = static::getContainer()->get(RunListener::class);
        $handed = 0;
        while ([] !== $envelopes = [...$receiver->get()]) {
            foreach ($envelopes as $envelope) {
                $message = $envelope->getMessage();
                self::assertInstanceOf(ListenerToRun::class, $message);
                $run($message);
                $receiver->ack($envelope);
                ++$handed;
            }
        }

        self::assertSame(2, $handed);
        self::assertSame(['both'], $first->heard);
        self::assertSame(['both'], $second->heard);
    }

    public function testAMessageNamingNoListenerOfItsEventFailsForGood(): void
    {
        self::bootKernel();
        $run = static::getContainer()->get(RunListener::class);

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $run(new ListenerToRun(new SomethingHappened('orphan'), RecordingListener::class.'::gone'));
    }

    /** @return array{OutboxDomainEvents, RecordingListener, RecordingListener} */
    private function outboxWithTwoListeners(): array
    {
        self::bootKernel();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $first = new RecordingListener();
        $second = new RecordingListener();
        $dispatcher->addListener(SomethingHappened::class, [$first, 'onHappened']);
        $dispatcher->addListener(SomethingHappened::class, [$second, 'alsoOnHappened']);
        self::assertNotSame(ListenerNames::of([$first, 'onHappened']), ListenerNames::of([$second, 'alsoOnHappened']));

        return [new OutboxDomainEvents($dispatcher, static::getContainer()->get(MessageBusInterface::class)), $first, $second];
    }

    private function queued(): int
    {
        $connection = static::getContainer()->get(Connection::class);

        $count = $connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'events' AND delivered_at IS NULL");
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
