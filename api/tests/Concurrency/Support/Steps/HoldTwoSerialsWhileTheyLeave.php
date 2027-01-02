<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\Reversal\TakeBackStockMovement;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Infrastructure\Erasure\StockResetErasure;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 holds the serial numbers `first` and `second` of a product by code, as a receipt of both does, taking the
 * second only once racer 1 waits. Racer 1 takes both off the shelves: their receipt cancelled when `lines` names its
 * lines, else the whole stock reset.
 */
final class HoldTwoSerialsWhileTheyLeave implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        $signal = Rows::int($arguments['signal'] ?? null);
        $connection = $container->get('doctrine.dbal.default_connection');

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $index, $arguments, $text, $signal): string {
            if (0 === $index) {
                $lots = $container->get(StockLotRepository::class);
                $lots->lock(Uuid::fromString($text('product')), $text('first'));
                Signal::raise($connection, $signal);
                Signal::awaitAnotherBlocked($connection);
                $lots->lock(Uuid::fromString($text('product')), $text('second'));

                return 'held';
            }
            $company = RacerContext::company($container, $arguments);
            Signal::await($connection, $signal);
            if (!isset($arguments['lines'])) {
                return $container->get(StockResetErasure::class)->erase($company, Uuid::v7(), Uuid::fromString($text('actor'))).' reset';
            }
            $container->get(TakeBackStockMovement::class)->takeBackReceived($company, \array_map(Uuid::fromString(...), explode(' ', $text('lines'))), null, false);

            return 'taken back';
        });
    }
}
