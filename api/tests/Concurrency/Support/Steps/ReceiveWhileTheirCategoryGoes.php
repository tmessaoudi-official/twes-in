<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 receives two goods filed under one category, `high` before `low` as their ids sort, each line written before the
 * next as a delivery writes them. Racer 1 makes their category go in between, as `act` says (FileWhileItsCategoryGoes):
 * the second line is written once racer 1 waits, or is done without waiting. Racer 0 answers how many receipts it wrote.
 */
final class ReceiveWhileTheirCategoryGoes implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        $connection = $container->get('doctrine.dbal.default_connection');
        $signal = Rows::int($arguments['signal'] ?? null);
        if (1 === $index) {
            RacerContext::provedAgain($container, $id('actor'));
            Signal::await($connection, $signal);
            try {
                return FileWhileItsCategoryGoes::gone($container, $company, $arguments, $id('actor'));
            } finally {
                // Held until racer 0 has gone, or it could end between two of its looks.
                Signal::raise($connection, $signal + 1);
                Signal::awaitLowered($connection, $signal);
            }
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $id, $signal): int {
            $written = ReceiveInOppositeOrders::received($container, $company, $id('place'), $id('high'));
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlockedOrDone($connection, $signal);

            return $written + ReceiveInOppositeOrders::received($container, $company, $id('place'), $id('low'));
        });
    }
}
