<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Records\Application\RestoreRecords;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 issues the draft `invoice`, holding it as an issue first does, and goes on to its goods only once racer 1
 * waits; racer 1 merges the product `merged` into `kept` as « Fusionner » does after the step-up, or, `undoing` that
 * merge, takes it back.
 */
final class MergeWhileIssuing implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        [$actor, $signal] = [$id('actor'), Rows::int($arguments['signal'] ?? null)];
        $connection = $container->get('doctrine.dbal.default_connection');
        if (1 === $index) {
            RacerContext::provedAgain($container, $actor);
            Signal::await($connection, $signal);
            if (\is_string($arguments['undoing'] ?? null)) {
                return $container->get(RestoreRecords::class)->handle($company, $id('undoing'), $actor)->getId()->toRfc4122();
            }

            return CarryMergedStockWhileReceiving::merge($container, $company, $id('kept'), [$id('merged')], $actor)->toRfc4122();
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $id, $actor, $signal): ?string {
            $container->get(InvoiceRepository::class)->lockedOfIdInCompany($id('invoice'), $company->getId());
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return $container->get(InvoiceWorkflow::class)->issue($company, $id('invoice'), $actor)->getNumber();
        });
    }
}
