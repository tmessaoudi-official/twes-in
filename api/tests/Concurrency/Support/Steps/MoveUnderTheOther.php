<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Application\Category\ManageProductCategories;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Two records of `kind`, `ids`, each moved under the other by a racer of its own, in a unit of work that stays open
 * `lingerMs` after the move: the racer behind has read the tree before the first move committed.
 */
final class MoveUnderTheOther implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $moved = Uuid::fromString(RacerContext::mine($arguments, 'ids', $index));
        $under = Uuid::fromString(RacerContext::mine($arguments, 'ids', 1 - $index));
        $kind = Rows::text($arguments['kind'] ?? null);
        $name = 'Z'.$index;

        $container->get(Transactions::class)->run(static function () use ($container, $company, $moved, $under, $kind, $name, $arguments): void {
            match ($kind) {
                'product_category' => $container->get(ManageProductCategories::class)->revise($company, $moved, $name, $under, null),
                'expense_category' => $container->get(ManageExpenseCategories::class)->revise($company, $moved, $name, $under, true, null),
                'stock_location' => $container->get(ManageStockLocations::class)->revise($company, $moved, $under, StockLocationKind::Zone, $name, $name, null),
                default => throw new \LogicException(\sprintf('No tree of %s is raced.', $kind)),
            };
            usleep(1000 * Rows::int($arguments['lingerMs'] ?? 0));
        });

        return $moved->toRfc4122();
    }
}
