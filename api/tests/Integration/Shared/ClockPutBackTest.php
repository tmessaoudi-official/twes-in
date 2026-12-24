<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Scheduler\Schedule;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A computer whose clock ran ahead, then was put right: the schedule's last run is dated in days still to come, and
 * every task is counted from it, so none would run before that day is reached.
 */
final class ClockPutBackTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string CHECKPOINT = 'scheduler_checkpoint_default';

    protected function tearDown(): void
    {
        self::cache()->delete(self::CHECKPOINT);
        parent::tearDown();
    }

    public function testTheTasksRunAgainOnceTheWorkerStartsOnTheRightClock(): void
    {
        self::lastRunAt('2027-01-10 09:00:00');
        self::mockTime('2026-12-10 09:00:00');

        self::startWorker('async', 'scheduler_default');

        self::assertSame([0, 1], self::runsDueNowAndAQuarterLater(), 'the pass of the next quarter hour is due, not the one of a month later');
    }

    /** What was missed while the computer was off is still made up: only a last run dated ahead is let go. */
    public function testALastRunInThePastIsKept(): void
    {
        self::lastRunAt('2026-12-10 07:00:00');
        self::mockTime('2026-12-10 09:00:00');

        self::startWorker('async', 'scheduler_default');

        self::assertSame([1, 1], self::runsDueNowAndAQuarterLater(), 'the missed pass is made up at once');
    }

    /** The clock is corrected by a second now and then: the last run is still the last run. */
    public function testAClockCorrectedByASecondChangesNothing(): void
    {
        self::lastRunAt('2026-12-10 09:00:01');
        self::mockTime('2026-12-10 09:00:00');

        self::startWorker('async', 'scheduler_default');

        self::assertSame('09:00:01', self::keptLastRun()->format('H:i:s'));
    }

    /** The other consumers read no schedule, and start beside the worker: they leave its last run to it. */
    public function testAConsumerOfAnotherQueueLeavesTheScheduleAlone(): void
    {
        self::lastRunAt('2027-01-10 09:00:00');
        self::mockTime('2026-12-10 09:00:00');

        self::startWorker('imports');

        self::assertSame('2027-01-10', self::keptLastRun()->format('Y-m-d'));
    }

    /**
     * A consumer already running counts its hour, and its next pass, on the clock it started with: put back a month, both
     * are a month away. It leaves, and its container starts it again on the right one.
     */
    public function testAConsumerRunningWhenTheClockIsPutBackLeaves(): void
    {
        self::mockTime('2027-01-10 09:00:00');

        self::assertSame(3, self::roundsBeforeLeaving(putBackAt: 3, to: '2026-12-10 09:00:00'), 'it leaves on the round that finds the clock put back');
    }

    public function testAConsumerKeepsRunningThroughACorrectionOfASecond(): void
    {
        self::mockTime('2026-12-10 09:00:01');

        self::assertSame(6, self::roundsBeforeLeaving(putBackAt: 3, to: '2026-12-10 09:00:00'), 'it runs until the test ends it');
    }

    private static function lastRunAt(string $moment): void
    {
        self::cache()->delete(self::CHECKPOINT);
        self::checkpoint()->save(new \DateTimeImmutable($moment.' UTC'), 3);
    }

    private static function keptLastRun(): \DateTimeImmutable
    {
        $checkpoint = self::checkpoint();
        $checkpoint->acquire(Clock::get()->now());

        return $checkpoint->time()->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function startWorker(string ...$transports): void
    {
        $receiver = new class implements ReceiverInterface {
            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };
        self::dispatcher()->dispatch(new WorkerStartedEvent(new Worker(array_fill_keys($transports, $receiver), new MessageBus())));
    }

    /** @return array{int, int} how many passes of a quarter-hourly task are due now, then a quarter of an hour later */
    private static function runsDueNowAndAQuarterLater(): array
    {
        $provider = new class(new Schedule(self::cache())) implements ScheduleProviderInterface {
            public function __construct(private readonly Schedule $schedule)
            {
            }

            public function getSchedule(): SymfonySchedule
            {
                return $this->schedule->getSchedule()->add(RecurringMessage::every('15 minutes', new \stdClass()));
            }
        };
        $generator = new MessageGenerator($provider, 'default', Clock::get());
        $now = iterator_count($generator->getMessages());
        Clock::get()->sleep(15 * 60);

        return [$now, iterator_count($generator->getMessages())];
    }

    private static function roundsBeforeLeaving(int $putBackAt, string $to): int
    {
        $receiver = new class($putBackAt, static fn () => self::mockTime($to)) implements ReceiverInterface {
            public int $rounds = 0;
            public ?Worker $worker = null;

            /** @param \Closure(): mixed $putBack */
            public function __construct(private readonly int $putBackAt, private readonly \Closure $putBack)
            {
            }

            public function get(): iterable
            {
                if (++$this->rounds === $this->putBackAt) {
                    ($this->putBack)();
                }
                if ($this->rounds >= 6) {
                    $this->worker?->stop();
                }

                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };
        $receiver->worker = new Worker(['imports' => $receiver], new MessageBus(), self::dispatcher(), clock: Clock::get());
        $receiver->worker->run(['sleep' => 0, 'time_limit' => 3600]);

        return $receiver->rounds;
    }

    private static function checkpoint(): Checkpoint
    {
        return new Checkpoint(self::CHECKPOINT, null, self::cache());
    }

    private static function cache(): CacheInterface
    {
        $cache = self::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheInterface::class, $cache);

        return $cache;
    }

    private static function dispatcher(): EventDispatcherInterface
    {
        return self::getContainer()->get(EventDispatcherInterface::class);
    }
}
