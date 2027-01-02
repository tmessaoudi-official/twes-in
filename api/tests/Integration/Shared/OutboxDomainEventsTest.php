<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\DataHealth\Application\DataFinding;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\DataHealth\EventListenerChecks;
use App\Shared\Infrastructure\Doctrine\CommittedWork;
use App\Shared\Infrastructure\Events\ListenerNames;
use App\Shared\Infrastructure\Events\ListenerToRun;
use App\Shared\Infrastructure\Events\OutboxDomainEvents;
use App\Shared\Infrastructure\Events\RunListener;
use App\Tests\Support\Events\RecordingListener;
use App\Tests\Support\Events\SomethingHappened;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;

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

    /** A publish outside any unit of work would be stored on its own, after or without the change: it is refused. */
    public function testAPublishOutsideAChangesTransactionIsRefused(): void
    {
        [$outbox] = $this->outboxWithTwoListeners();

        try {
            $outbox->publish(new SomethingHappened('alone'));
            self::fail('a publish outside a transaction is refused');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('inside the transaction', $refused->getMessage());
        }
        self::assertSame(0, $this->queued());
    }

    public function testEachMessageRunsTheOneListenerItNamesOnce(): void
    {
        [$outbox, $first, $second] = $this->outboxWithTwoListeners();
        static::getContainer()->get(Transactions::class)->run(static fn () => $outbox->publish(new SomethingHappened('both')));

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

    /**
     * A listener whose retries are spent is set aside on the failed transport, its effect missing while its change stands:
     * the data check counts each one under the company its event names, and whatever else failed is not its business.
     */
    public function testAListenerSetAsideForGoodIsFoundUnderItsCompany(): void
    {
        self::bootKernel();
        $failed = static::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(TransportInterface::class, $failed);
        $acme = Uuid::v7();
        $listener = RecordingListener::class.'::onHappened';
        $failed->send(new Envelope(new ListenerToRun(new SomethingHappened('first', $acme), $listener)));
        $failed->send(new Envelope(new ListenerToRun(new SomethingHappened('second', $acme), $listener)));
        $failed->send(new Envelope(new ListenerToRun(new SomethingHappened('of nobody'), $listener)));
        $failed->send(new Envelope(new \stdClass()));

        $findings = [...static::getContainer()->get(EventListenerChecks::class)->findings(EventListenerChecks::NOT_RUN)];

        self::assertSame([
            [$acme->toRfc4122(), '2 runs of '.$listener],
            [null, '1 runs of '.$listener],
        ], \array_map(static fn (DataFinding $finding): array => [$finding->companyId?->toRfc4122(), strstr($finding->detail, ' set aside', true)], $findings));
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

        return [new OutboxDomainEvents($dispatcher, static::getContainer()->get(MessageBusInterface::class), static::getContainer()->get(CommittedWork::class)), $first, $second];
    }

    private function queued(): int
    {
        $connection = static::getContainer()->get(Connection::class);

        $count = $connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'events' AND delivered_at IS NULL");
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
