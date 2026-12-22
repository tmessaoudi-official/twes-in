<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Scanning\Infrastructure\Scheduler;

use App\Module\Scanning\Domain\Model\ScanPairing;
use App\Module\Scanning\Domain\Repository\ScanPairingRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Forgets, on the worker's schedule, each phone lent as a scanner once it has been over for a day: its row names who lent
 * it and from which tab, and nothing reads it any more. Running it twice, or on two workers, forgets nothing more.
 */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class ForgetEndedPairings
{
    public function __construct(private ScanPairingRepository $pairings, private ClockInterface $clock, private LoggerInterface $logger)
    {
    }

    public function __invoke(): void
    {
        $forgotten = $this->pairings->forgetOverBefore($this->clock->now()->modify('-'.ScanPairing::FORGOTTEN_AFTER_SECONDS.' seconds'));
        if ($forgotten > 0) {
            $this->logger->info('{count} phones lent as scanners were over and are forgotten', ['count' => $forgotten]);
        }
    }
}
