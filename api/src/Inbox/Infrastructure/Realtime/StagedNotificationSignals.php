<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Realtime;

use App\Inbox\Application\NotificationSignals;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Infrastructure\Doctrine\StagedUntilCommit;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds a notification's push until DoctrineTransactions commits its outermost level, so a screen hearing it reads
 * rows that are there, and forgets it when the unit rolls back. Unlike a live change, a push said outside any unit is
 * sent at once rather than dropped: the scheduled runs, the worker's handlers and the console tell people outside a
 * unit, and their rows are already written. The depth is counted here, as the connection's own is held open around
 * every test.
 */
final class StagedNotificationSignals implements NotificationSignals, StagedUntilCommit, ResetInterface
{
    private int $depth = 0;

    /** @var list<array{channel: string, data: array<string, mixed>}> */
    private array $staged = [];

    public function __construct(private readonly RealtimePublisher $publisher)
    {
    }

    public function ring(string $channel, array $data): void
    {
        if (0 === $this->depth) {
            $this->publisher->push($channel, $data);

            return;
        }
        $this->staged[] = ['channel' => $channel, 'data' => $data];
    }

    public function begin(): void
    {
        ++$this->depth;
    }

    public function commit(): void
    {
        if (--$this->depth > 0) {
            return;
        }
        $this->depth = 0;
        $staged = $this->staged;
        $this->staged = [];
        foreach ($staged as $push) {
            $this->publisher->push($push['channel'], $push['data']);
        }
    }

    public function rollBack(): void
    {
        if (--$this->depth <= 0) {
            $this->depth = 0;
            $this->staged = [];
        }
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->staged = [];
    }
}
