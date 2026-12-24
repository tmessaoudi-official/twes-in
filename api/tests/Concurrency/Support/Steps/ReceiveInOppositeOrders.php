<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\OrderedGoods;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Two deliveries of the same two goods, `low` and `high` as their ids sort, received at once at `place`. Racer 0's names
 * them in that order and holds the first before racer 1, whose delivery names them the other way round, begins; it takes
 * the second only once racer 1 waits. Each answers how many receipts it wrote.
 */
final class ReceiveInOppositeOrders implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        [$low, $high, $place, $signal] = [$id('low'), $id('high'), $id('place'), Rows::int($arguments['signal'] ?? null)];
        $connection = $container->get('doctrine.dbal.default_connection');
        if (1 === $index) {
            Signal::await($connection, $signal);

            return self::received($container, $company, $place, $high, $low);
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $place, $low, $high, $signal): int {
            $container->get(StockMovementRepository::class)->lockValueOf($low);
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return self::received($container, $company, $place, $low, $high);
        });
    }

    private static function received(TestContainer $container, Company $company, Uuid $place, Uuid ...$products): int
    {
        $lines = array_map(static fn (Uuid $product): OrderedGoods => new OrderedGoods(Uuid::v7(), $product, RacerContext::unitOf($container, $product), $place, '3', null, null, false), array_values($products));
        \assert([] !== $lines);

        return \count($container->get(KeepStock::class)->receiveOrdered($company, $lines, new ReceiptDocument(), null, null));
    }
}
