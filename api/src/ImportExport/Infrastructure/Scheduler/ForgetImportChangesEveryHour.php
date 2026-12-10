<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Scheduler;

use App\ImportExport\Domain\Repository\ImportRunRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Forgets what each import changed, a customer's name or address among it, once neither its undo nor that undo's
 * restore can come: an undo made at the last moment of the run's window stays in « Récemment supprimés » at most the
 * operator's longest undo window more, so its cells are kept that long past the run's own.
 */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class ForgetImportChangesEveryHour
{
    public function __construct(
        private ImportRunRepository $runs,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.records.undoable_for')] private string $undoableFor,
    ) {
    }

    public function __invoke(): void
    {
        $window = new \DateInterval($this->undoableFor);
        $ended = $this->clock->now()->sub($window);
        $forgotten = $this->runs->forgetChanges($ended, $ended->sub($window));
        if ($forgotten > 0) {
            $this->logger->info('{count} records an import changed were forgotten, their undo and its restore past', ['count' => $forgotten]);
        }
    }
}
