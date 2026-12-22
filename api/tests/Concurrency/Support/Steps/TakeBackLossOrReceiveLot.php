<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Reversal\TakeBackStockMovement;
use App\Module\Inventory\Domain\ValueObject\NamedLot;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * The first racer takes back `movement`, a serial number's loss; the second receives that number, `lot`, at `location`.
 * Each stays in its unit of work `lingerMs` after it, so neither has committed when the other reads what is in stock.
 */
final class TakeBackLossOrReceiveLot implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);

        return $container->get(Transactions::class)->run(static function () use ($container, $index, $arguments, $company): string {
            $written = 0 === $index
                ? $container->get(TakeBackStockMovement::class)->takeBack($company, Uuid::fromString(Rows::text($arguments['movement'] ?? null)), null, false)
                : $container->get(KeepStock::class)->receive(
                    $company,
                    Uuid::fromString(Rows::text($arguments['product'] ?? null)),
                    Uuid::fromString(Rows::text($arguments['location'] ?? null)),
                    '1',
                    null,
                    new NamedLot(Rows::text($arguments['lot'] ?? null)),
                );
            usleep(1000 * Rows::int($arguments['lingerMs'] ?? null));

            return $written->getId()->toRfc4122();
        });
    }
}
