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
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 receives three of `product` at `place`, holding its stock first and writing the receipt, which needs the
 * product's own row, only once racer 1 waits; racer 1 imports the file `csv` changing that product and its stock, once
 * and with no second try, or takes back the import `run` that did.
 */
final class ImportWhileReceiving implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $connection = $container->get('doctrine.dbal.default_connection');
        $signal = Rows::int($arguments['signal'] ?? null);
        if (1 === $index) {
            Signal::await($connection, $signal);

            return isset($arguments['run']) ? new UndoImportRun()->run($container, $index, $arguments) : new ImportFileAndLinger()->run($container, $index, $arguments);
        }
        $company = RacerContext::company($container, $arguments);
        [$product, $place] = [Uuid::fromString(Rows::text($arguments['product'] ?? null)), Uuid::fromString(Rows::text($arguments['place'] ?? null))];

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $product, $place, $signal): int {
            $container->get(StockMovementRepository::class)->lockValueOf($product);
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return \count($container->get(KeepStock::class)->receiveOrdered($company, [new OrderedGoods(Uuid::v7(), $product, RacerContext::unitOf($container, $product), $place, '3', null, null, false)], new ReceiptDocument(), null, null));
        });
    }
}
