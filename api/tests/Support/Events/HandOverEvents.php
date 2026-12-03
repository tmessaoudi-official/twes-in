<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support\Events;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * The worker's part, played in the tests: what the outbox holds is handed to the bus as `messenger:consume events` would,
 * once a request has answered (kernel.terminate, after the company filter is lifted, as the worker reads with none), or
 * when a case that makes a change without a request asks for it. A listener that fails is set aside, as the worker sets
 * it aside once its retries are spent, and the others still run; the case's teardown reds on any failure it did not
 * expect (`ApiTestCase`), so a listener broken by a change is never read as an effect that simply has not landed.
 */
final class HandOverEvents
{
    /** @var list<string> each failure since the case began, by the listener it named and what it threw */
    private static array $failures = [];

    /** @var list<object> each message run since the case began, which again() hands over a second time */
    private static array $ran = [];

    public function __construct(
        #[Autowire(service: 'messenger.transport.events')] private readonly ReceiverInterface $outbox,
        private readonly MessageBusInterface $bus,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    /** Runs what the outbox holds, what its listeners publish in turn included, until nothing is left; how many ran. */
    public function run(): int
    {
        $handed = 0;
        while ([] !== $envelopes = [...$this->outbox->get()]) {
            foreach ($envelopes as $envelope) {
                ++$handed;
                // Each message read afresh, as the worker clears its entity managers between two: what the request held in
                // memory is not what a listener running later would find.
                $this->forgetLoaded();
                try {
                    $this->bus->dispatch($envelope->with(new ReceivedStamp('events')));
                } catch (\Throwable $failure) {
                    $this->outbox->reject($envelope);
                    $message = $envelope->getMessage();
                    // What the listener threw, not the bus's wrapping of it.
                    $cause = $failure instanceof HandlerFailedException ? ($failure->getPrevious() ?? $failure) : $failure;
                    self::$failures[] = \sprintf('%s: %s', property_exists($message, 'listener') && \is_string($message->listener) ? $message->listener : $message::class, $cause->getMessage());
                    continue;
                }
                $this->outbox->ack($envelope);
                self::$ran[] = $envelope->getMessage();
            }
        }

        return $handed;
    }

    /**
     * Hands every message run since the case began to the bus once more, as the worker does when a consumer died after
     * the listener's work and before its acknowledgement: what each listener does must then be done once. The messages
     * it handed again, forgotten.
     *
     * @return list<object>
     */
    public function again(): array
    {
        $ran = self::$ran;
        self::$ran = [];
        foreach ($ran as $message) {
            $this->forgetLoaded();
            $this->bus->dispatch(new Envelope($message, [new ReceivedStamp('events')]));
        }

        return $ran;
    }

    private function forgetLoaded(): void
    {
        foreach ($this->doctrine->getManagers() as $manager) {
            $manager->clear();
        }
    }

    public function onTerminate(): void
    {
        $this->run();
    }

    /** What a case before left, forgotten as a case begins. */
    public static function forget(): void
    {
        self::$failures = [];
        self::$ran = [];
    }

    /** @return list<string> the failures since the last call, forgotten */
    public static function takeFailures(): array
    {
        $failures = self::$failures;
        self::$failures = [];

        return $failures;
    }
}
