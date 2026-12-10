<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Steps\MoveSaleStockAndLinger;
use Symfony\Component\Uid\Uuid;

/**
 * One invoice's stock moved twice at once, as a redelivered message or the replay command beside the worker moves it:
 * the goods leave once and the run behind ends quietly. Asked only before the move's transaction, « has this document
 * moved? » answers no to both; the movements' unique key then refuses the second write, a failure the listener records
 * and tells the stock keepers as a move that never happened.
 */
final class StockMoveRaceTest extends SaleRaceTestCase
{
    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '5';
    }

    public function testOneInvoicesStockMovedTwiceAtOnceLeavesOnce(): void
    {
        $establishments = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId());
        self::assertNotSame([], $establishments);
        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $establishments[0]->getId()->toRfc4122(),
            'source' => Uuid::v7()->toRfc4122(),
            'lingerMs' => 1500,
        ]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
        }
        self::assertSame(['4.000'], array_column($this->levels(), 'quantity'), 'one unit left once, however many times its move ran');
    }
}
