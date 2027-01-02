<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 is the import worker running the job `job`, whose file takes the first of `products` last; racer 1 moves the
 * stock of the invoice `invoice` selling one of each, as the outbox does, having reached the first already: each then holds what
 * the other waits on, and the import, which waited first, is the one PostgreSQL stops.
 */
final class ImportWhileSelling implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $connection = $container->get('doctrine.dbal.default_connection');
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        $signal = Rows::int($arguments['signal'] ?? null);
        if (0 === $index) {
            Signal::await($connection, $signal);
            $container->get(RunImportJob::class)(new ImportToRun($id('job')));

            return null;
        }
        $company = RacerContext::company($container, $arguments);
        $products = [Uuid::fromString(RacerContext::mine($arguments, 'products', 0)), Uuid::fromString(RacerContext::mine($arguments, 'products', 1))];
        $sold = \array_map(static fn (Uuid $product): DeliveredQuantity => new DeliveredQuantity($product, '1', self::unitOf($container, $product)), $products);
        $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $id, $signal, $products, $sold): void {
            $container->get(StockMovementRepository::class)->lockStockOf($products[0], $id('place'));
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);
            $container->get(MoveStockForDeliveryNotes::class)->invoiced($id('invoice'), $company->getId(), $id('establishment'), $sold);
        });

        return null;
    }

    private static function unitOf(TestContainer $container, Uuid $product): Uuid
    {
        return ($container->get(EntityManagerInterface::class)->find(Product::class, $product) ?? throw new \LogicException('The race names no product of the stress database.'))->getUnit()->getId();
    }
}
