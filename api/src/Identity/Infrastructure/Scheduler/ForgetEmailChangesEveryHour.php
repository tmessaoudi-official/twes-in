<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Scheduler;

use App\Identity\Domain\Repository\EmailChangeRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Forgets the addresses asked for and never confirmed: one may be somebody's who has nothing to do with the account. */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class ForgetEmailChangesEveryHour
{
    public function __construct(private EmailChangeRepository $changes, private ClockInterface $clock, private LoggerInterface $logger)
    {
    }

    public function __invoke(): void
    {
        $forgotten = $this->changes->removeExpiredBefore($this->clock->now());
        if ($forgotten > 0) {
            $this->logger->info('{count} changes of address nobody confirmed were forgotten', ['count' => $forgotten]);
        }
    }
}
