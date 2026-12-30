<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Erasure\Application\EraseData;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 issues the draft `invoice`: it holds the invoice, as every issue does first, and takes its goods out once
 * racer 1 waits. Racer 1 is the owner erasing the drafts and the stock together.
 */
final class EraseWhileIssuing implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $actor = Uuid::fromString(Rows::text($arguments['actor'] ?? null));
        $invoice = Uuid::fromString(Rows::text($arguments['invoice'] ?? null));
        $signal = Rows::int($arguments['signal'] ?? null);
        $connection = $container->get('doctrine.dbal.default_connection');
        if (1 === $index) {
            RacerContext::provedAgain($container, $actor);
            Signal::await($connection, $signal);

            return $container->get(EraseData::class)->handle($company, $actor, ['drafts', 'stock_reset'])->getCounts();
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $invoice, $actor, $signal): ?string {
            $container->get(InvoiceRepository::class)->lockedOfIdInCompany($invoice, $company->getId());
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return $container->get(InvoiceWorkflow::class)->issue($company, $invoice, $actor)->getNumber();
        });
    }
}
