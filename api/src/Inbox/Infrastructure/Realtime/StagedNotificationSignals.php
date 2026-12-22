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
 * rows that are there, and forgets it when its own unit rolls back, the one around it committing or not. Unlike a live
 * change, a push said outside any unit is sent at once rather than dropped: the scheduled runs, the worker's handlers
 * and the console tell people outside a unit, and their rows are already written. The levels are kept here, as the
 * connection's own is held open around every test.
 */
final class StagedNotificationSignals implements NotificationSignals, StagedUntilCommit, ResetInterface
{
    /** @var list<list<array{channel: string, data: array<string, mixed>}>> what each open level said, the innermost last */
    private array $levels = [];

    public function __construct(private readonly RealtimePublisher $publisher)
    {
    }

    public function ring(string $channel, array $data): void
    {
        if ([] === $this->levels) {
            $this->publisher->push($channel, $data);

            return;
        }
        $this->levels[\count($this->levels) - 1][] = ['channel' => $channel, 'data' => $data];
    }

    public function begin(): void
    {
        $this->levels[] = [];
    }

    public function commit(): void
    {
        $level = array_pop($this->levels) ?? [];
        if ([] !== $this->levels) {
            $outer = \count($this->levels) - 1;
            foreach ($level as $push) {
                $this->levels[$outer][] = $push;
            }

            return;
        }
        foreach ($level as $push) {
            $this->publisher->push($push['channel'], $push['data']);
        }
    }

    public function rollBack(): void
    {
        array_pop($this->levels);
    }

    public function reset(): void
    {
        $this->levels = [];
    }
}
