<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 makes the journal's file as the worker does and answers it; racer 1 records one entry after another for as
 * long as `recordingMs`, each newer than the last, so every page the file reads meets a list that moved.
 */
final class ExportWhileRecording implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $actor = Uuid::fromString(Rows::text($arguments['actor'] ?? null));
        if (0 === $index) {
            $job = ImportJob::export(Uuid::v7(), $company, 'activity', $actor, 'csv', ['entityType' => ['customer']], 'activity.csv', 'fr', true, $container->get(ClockInterface::class)->now());
            $jobs = $container->get(ImportJobRepository::class);
            $container->get(Transactions::class)->run(static fn () => $jobs->add($job, null));
            $container->get(RunImportJob::class)(new ImportToRun($job->getId()));

            return $jobs->bytesOf($job->getId());
        }
        $connection = $container->get(Connection::class);
        $now = $container->get(ClockInterface::class)->now();
        $until = hrtime(true) + 1_000_000 * (\is_int($arguments['recordingMs'] ?? null) ? $arguments['recordingMs'] : 0);
        $recorded = 0;
        while (hrtime(true) < $until) {
            $connection->insert('audit_log', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $company->getId()->toRfc4122(), 'entity_type' => 'customer', 'entity_id' => Uuid::v7()->toRfc4122(), 'action' => 'customer.revised', 'actor_user_id' => $actor->toRfc4122(), 'changes' => '{}', 'at' => $now->format('Y-m-d H:i:s')]);
            ++$recorded;
        }

        return $recorded;
    }
}
