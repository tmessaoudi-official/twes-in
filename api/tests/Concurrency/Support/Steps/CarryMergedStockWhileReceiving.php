<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Merge\CarryMergedStock;
use App\Module\Inventory\Application\OrderedGoods;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Of three goods, `low`, `middle` and `high` as their ids sort, racer 1 carries the stock of the first two to the third,
 * as merging them into it does; racer 0 meanwhile receives a delivery of the last two at `place`, holding the first of
 * its own before racer 1 begins and the second only once racer 1 waits.
 */
final class CarryMergedStockWhileReceiving implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        [$low, $middle, $high, $place, $actor, $signal] = [$id('low'), $id('middle'), $id('high'), $id('place'), $id('actor'), Rows::int($arguments['signal'] ?? null)];
        $connection = $container->get('doctrine.dbal.default_connection');
        if (1 === $index) {
            Signal::await($connection, $signal);
            $container->get(Transactions::class)->run(static fn () => $container->get(CarryMergedStock::class)->carry($company->getId(), Uuid::v7(), $high, [$low, $middle], true, $actor));

            return null;
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $middle, $high, $place, $signal): int {
            $container->get(StockMovementRepository::class)->lockValueOf($middle);
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);
            $line = static fn (Uuid $product): OrderedGoods => new OrderedGoods(Uuid::v7(), $product, RacerContext::unitOf($container, $product), $place, '3', null, null, false);

            return \count($container->get(KeepStock::class)->receiveOrdered($company, [$line($middle), $line($high)], new ReceiptDocument(), null, null));
        });
    }
}
