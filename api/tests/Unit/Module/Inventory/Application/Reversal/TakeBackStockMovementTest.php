<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Application\Reversal;

use App\Fiscal\Domain\Model\Unit;
use App\Module\Inventory\Application\Reversal\TakeBackStockMovement;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryStockLots;
use App\Tests\Support\InMemoryStockMovements;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class TakeBackStockMovementTest extends TestCase
{
    /**
     * Read again before every place it touches is held, a movement could be taken back at the cost it had before
     * somebody else, whom this one waited for, entered another.
     */
    public function testAMovementIsReadAgainOnlyOnceTheStockOfAllItsLegsIsHeld(): void
    {
        $clock = new MockClock('2026-09-15 09:00:00');
        $now = $clock->now();
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        $shop = Establishment::create($company, '000', 'Siège', true, $now);
        $site = StockLocation::defaultOf($shop, $now);
        $rack = StockLocation::create($shop, $site, StockLocationKind::Rack, 'R1', 'Rack 1', $now);
        $drill = Product::create($company, 'ART-001', new ProductDetails('Perceuse', null, ProductKind::Goods, '10', '5'), Unit::create($company, 'C62', 'Pièce', 0, 1, $now), null, [], $now);
        $transactions = new FakeTransactions();
        $movements = new InMemoryStockMovements();
        $movements->transactions = $transactions;
        $receipt = StockMovement::receipt($drill, $site, '10', null, $now);
        $legs = StockMovement::move($drill, $site, $rack, '4', null, $now);
        $movements->save($receipt, ...$legs);
        $takeBack = new TakeBackStockMovement($movements, new InMemoryStockLots(), $transactions, $clock, new RecordingLiveChanges($transactions));
        $places = \array_map(static fn (StockLocation $place): string => 'lock '.$drill->getId()->toRfc4122().' '.$place->getId()->toRfc4122().' in transaction', [$site, $rack]);
        sort($places);

        $movements->calls = [];
        $takeBack->takeBack($company, $legs[1]->getId(), null, false);
        self::assertSame([...$places, ...\array_map(static fn (StockMovement $leg): string => 'readAgain '.$leg->getId()->toRfc4122(), $legs)], \array_slice($movements->calls, 0, 4), 'a move: both its places, then both its legs');

        $asked = \count($movements->calls);
        $takeBack->takeBack($company, $receipt->getId(), null, false);
        self::assertSame(['lock '.$drill->getId()->toRfc4122().' '.$site->getId()->toRfc4122().' in transaction', 'readAgain '.$receipt->getId()->toRfc4122()], \array_slice($movements->calls, $asked, 2));
    }
}
