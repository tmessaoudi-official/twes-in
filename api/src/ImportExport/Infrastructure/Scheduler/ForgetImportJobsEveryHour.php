<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Scheduler;

use App\ImportExport\Domain\Repository\ImportJobRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Forgets each job of the import worker once the operator's time has passed since it was asked for, ended or not: its
 * report may hold values of a file (a name refused), a file written for a person is kept on its job until then, and a
 * job nothing ran (its consumer down) still holds the file to import.
 */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class ForgetImportJobsEveryHour
{
    public function __construct(
        private ImportJobRepository $jobs,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: ImportJobBounds::KEPT_FOR)] private string $keptFor,
    ) {
    }

    public function __invoke(): void
    {
        $forgotten = $this->jobs->forgetSentBefore($this->clock->now()->sub(new \DateInterval($this->keptFor)));
        if ($forgotten > 0) {
            $this->logger->info('{count} import jobs were forgotten, their time past', ['count' => $forgotten]);
        }
    }
}
