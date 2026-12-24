<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Scheduler;

use Monolog\Attribute\WithMonologChannel;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The way back from a computer whose clock ran ahead, for the consumers. The schedule counts every task from its last
 * run, so one dated in a month still to come kept every task waiting for that month, without a word: a worker starting
 * finds it and counts from now again. A consumer already running holds its next pass and its hour to live on the clock it
 * started with, both a month away: it leaves, and its container starts it again. A clock corrected by less than a minute
 * is only being kept right.
 */
#[AsEventListener(event: WorkerStartedEvent::class, method: 'started')]
#[AsEventListener(event: WorkerRunningEvent::class, method: 'running')]
#[WithMonologChannel('messenger')]
final class ClockPutBack
{
    /** Where the worker reads the schedule (compose.yaml), and where Symfony's generator keeps its last run. */
    private const string TRANSPORT = 'scheduler_default';
    private const string LAST_RUN = 'scheduler_checkpoint_default';

    private ?\DateTimeImmutable $seenAt = null;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function started(WorkerStartedEvent $event): void
    {
        $now = $this->seenAt = $this->clock->now();
        if (!\in_array(self::TRANSPORT, $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            return;
        }
        $lastRun = new Checkpoint(self::LAST_RUN, null, $this->cache);
        $lastRun->acquire($now);
        if (!self::isAhead($lastRun->time(), $now)) {
            return;
        }
        // A checkpoint of its own: the one read would keep the moment the schedule first ran, which may be dated ahead too.
        new Checkpoint(self::LAST_RUN, null, $this->cache)->save($now, -1);
        $this->logger->warning('The schedule last ran at {lastRun}, later than now: the clock was put back, and its tasks are counted from now again.', ['lastRun' => $lastRun->time()->format(\DATE_ATOM)]);
    }

    public function running(WorkerRunningEvent $event): void
    {
        $now = $this->clock->now();
        if (null !== $this->seenAt && self::isAhead($this->seenAt, $now)) {
            $this->logger->warning('The clock was put back from {seenAt}: this consumer leaves, to be started again on the right one.', ['seenAt' => $this->seenAt->format(\DATE_ATOM)]);
            $event->getWorker()->stop();
        }
        $this->seenAt = $now;
    }

    private static function isAhead(\DateTimeImmutable $moment, \DateTimeImmutable $now): bool
    {
        return $moment > $now->modify('+1 minute');
    }
}
