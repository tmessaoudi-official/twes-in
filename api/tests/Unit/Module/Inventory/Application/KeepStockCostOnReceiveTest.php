<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Application;

use App\Fiscal\Domain\Model\Unit;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\ReceiptCost\GoodsGoneSince;
use App\Module\Inventory\Application\ReceiptCost\StockCostSettings;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\CostBasis;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Products\Application\ChangeProductCost;
use App\Module\Products\Application\PriceOnCostMove;
use App\Module\Products\Application\ProductPriceSettings;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\CostChangeSource;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Infrastructure\Inventory\ProductCostOnReceipt;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryEffects;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryProductCostChanges;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemoryStockLocations;
use App\Tests\Support\InMemoryStockLots;
use App\Tests\Support\InMemoryStockMovements;
use App\Tests\Support\NoIssuedInvoices;
use App\Tests\Support\NoSourceDeliveryNotes;
use App\Tests\Support\RecordingLiveChanges;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class KeepStockCostOnReceiveTest extends TestCase
{
    private InMemorySettings $settings;
    private InMemoryStockMovements $movements;
    private InMemoryProducts $products;
    private InMemoryProductCostChanges $history;
    private KeepStock $keep;
    private MockClock $clock;
    private Company $company;
    private StockLocation $site;
    private InMemoryStockLocations $locations;
    private Product $laptop;

    public function testInSuggestAReceiptKeepsTheCostUnlessThePersonAppliesTheLastPriceOrTheAverage(): void
    {
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1100');
        self::assertSame(['1000.0000', 0], [$this->laptop->getDetails()->costPrice, \count($this->history->changes)], 'asked nothing, applied nothing');

        $received = $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1300', CostBasis::Last);
        self::assertSame('1300.0000', $this->laptop->getDetails()->costPrice);
        $kept = $this->history->changes[0];
        self::assertSame(['1000.0000', '1300.0000', CostChangeSource::Receipt], [$kept->getOldCost(), $kept->getNewCost(), $kept->getSource()]);
        self::assertTrue($received->getId()->equals($kept->getSourceId()), 'the history names the receipt that moved the cost');

        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '20', null, null, '1000', CostBasis::Average);
        self::assertSame('1100.0000', $this->laptop->getDetails()->costPrice, '(10 x 1100 + 10 x 1300 + 20 x 1000) over 40, the receipt included');
    }

    public function testAutomaticLastAppliesTheTypedCostAndAReceiptTypedWithNoneChangesNothing(): void
    {
        $this->mode('manual');
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '2000');
        $this->mode('last');

        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '5', null);
        self::assertSame(['1000.0000', 0], [$this->laptop->getDetails()->costPrice, \count($this->history->changes)], 'saved, that receipt is valued at the average of 2000: a figure nobody typed, so not one to apply');

        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '5', null, null, '1300');
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '5', null);
        self::assertSame(['1300.0000', 1], [$this->laptop->getDetails()->costPrice, \count($this->history->changes)]);
    }

    public function testAutomaticAverageAppliesTheWeightedAverageWithoutBeingAsked(): void
    {
        $this->mode('average');

        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1200');
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1400');

        self::assertSame('1300.0000', $this->laptop->getDetails()->costPrice);
        self::assertCount(2, $this->history->changes);
    }

    public function testManualNeverAppliesWhateverIsAskedAndAnAutomaticModeIgnoresWhatWasAsked(): void
    {
        $this->mode('manual');
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1400', CostBasis::Last);
        self::assertSame(['1000.0000', 0], [$this->laptop->getDetails()->costPrice, \count($this->history->changes)]);

        $this->mode('last');
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1500', CostBasis::Average);
        self::assertSame('1500.0000', $this->laptop->getDetails()->costPrice, 'the company set the rule, not the person at the counter');
    }

    public function testAReceiptLiftingAStockSoldBelowNothingIsAveragedAtItsOwnCost(): void
    {
        // Sold below nothing, the two units left at the cost price; the three that come in at 1 fill that hole, so what
        // is on the shelf is one unit worth 1, not (3 - 20) over 1 = -17, a cost no product takes (audit E-4).
        $this->mode('average');
        $nail = $this->product('ART-002', '10');
        $this->movements->save(StockMovement::sale($nail, $this->site, '2', Uuid::v7(), new \DateTimeImmutable('2026-09-15 08:00:00')));

        $this->keep->receive($this->company, $nail->getId(), $this->site->getId(), '3', null, null, '1');

        self::assertSame('1.0000', $nail->getDetails()->costPrice);
        self::assertSame('1.0000', $this->movements->averageCostOf($nail));
    }

    public function testAReceiptLiftingAStockBelowNothingForgetsWhatTheMissingUnitsWereWorth(): void
    {
        $this->mode('average');
        $vice = $this->product('ART-003', '100');
        $this->movements->save(StockMovement::sale($vice, $this->site, '5', Uuid::v7(), new \DateTimeImmutable('2026-09-15 08:00:00')));

        $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, null, '60');

        self::assertSame('60.0000', $vice->getDetails()->costPrice, 'the five on the shelf came in at 60, not (600 - 500) over 5 = 20');
    }

    public function testACostEnteredLaterLiftsAStockBelowNothingAsTheReceiptWouldHaveAtThatCost(): void
    {
        // Five sold below nothing at the cost price of 100; ten come in « à compléter », valued at that 100 meanwhile.
        $this->mode('average');
        $vice = $this->product('ART-003', '100');
        $this->movements->save(StockMovement::sale($vice, $this->site, '5', Uuid::v7(), new \DateTimeImmutable('2026-09-15 08:00:00')));
        $receipt = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, costToComplete: true);
        self::assertTrue($receipt->isCostToComplete());
        self::assertSame('100.0000', $this->movements->averageCostOf($vice));

        $this->keep->enterCost($this->company, $receipt->getId(), '60', null, null);

        self::assertFalse($receipt->isCostToComplete());
        self::assertSame('60.0000', $this->movements->averageCostOf($vice), 'the five on the shelf came in at 60, as if typed on the receipt');
        self::assertSame('60.0000', $vice->getDetails()->costPrice);
        $this->expectException(StockMovementCostKnown::class);
        $this->keep->enterCost($this->company, $receipt->getId(), '70', null, null);
    }

    /**
     * Ten received at a provisional 5, their real cost of 8 entered after something left and came back: what came back was
     * never sold, so nothing of the difference goes to the cost of sales and each of the ten is worth 8.
     *
     * @param \Closure(Product, StockLocation, StockLocation, \DateTimeImmutable): list<StockMovement> $since
     * @param numeric-string|null                                                                      $booked
     */
    #[DataProvider('whatLeftAndCameBack')]
    public function testGoodsThatLeftAndCameBackAreNotSoldWhenALateCostIsSplit(\Closure $since, ?string $booked): void
    {
        $this->mode('average');
        $vice = $this->product('ART-003', '5');
        $receipt = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, costToComplete: true);
        $rack = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Rack, 'R1', 'Rack 1', new \DateTimeImmutable('2026-09-15 08:00:00'));
        foreach ($since($vice, $this->site, $rack, new \DateTimeImmutable('2026-09-15 10:00:00')) as $movement) {
            $this->movements->save($movement);
        }

        $this->keep->enterCost($this->company, $receipt->getId(), '8', null, null);

        $corrections = array_filter($this->movements->movements, static fn (StockMovement $m): bool => StockMovement::SOURCE_COST_CORRECTION === $m->getSourceType());
        self::assertSame(null === $booked ? [] : [$booked], array_values(\array_map(static fn (StockMovement $m): ?string => $m->getRevaluation(), $corrections)));
        self::assertSame('8.0000', $this->movements->averageCostOf($vice));
        self::assertSame('8.0000', $vice->getDetails()->costPrice);
    }

    /** @return iterable<string, array{\Closure(Product, StockLocation, StockLocation, \DateTimeImmutable): list<StockMovement>, numeric-string|null}> */
    public static function whatLeftAndCameBack(): iterable
    {
        yield 'a loss taken back' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $loss = StockMovement::loss($p, $site, '4', StockLossReason::Broken, null, null, $at);

            return [$loss, StockMovement::takenBack($loss, null, $at)];
        }, null];
        yield 'a move taken back' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $move = StockMovement::move($p, $site, $rack, '10', null, $at);

            return [...$move, ...\array_map(static fn (StockMovement $half): StockMovement => StockMovement::takenBack($half, null, $at), $move)];
        }, null];
        yield 'a later receipt taken back' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $later = StockMovement::receipt($p, $site, '5', null, $at, null, '20');

            return [$later, StockMovement::takenBack($later, null, $at)];
        }, null];
        yield 'a cancelled delivery note' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $out = StockMovement::delivery($p, $site, '4', Uuid::v7(), $at);

            return [$out, StockMovement::returnOfNote([$out], $at)];
        }, null];
        yield 'an invoice credited whole' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $invoice = Uuid::v7();
            $sale = StockMovement::sale($p, $site, '4', $invoice, $at);

            return [$sale, StockMovement::returnOfSales([$sale], '4', Uuid::v7(), $invoice, $at)];
        }, null];
        yield 'an invoice credited in part keeps the share of what stayed sold' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $invoice = Uuid::v7();
            $sale = StockMovement::sale($p, $site, '4', $invoice, $at);

            return [$sale, StockMovement::returnOfSales([$sale], '1', Uuid::v7(), $invoice, $at)];
        }, '-9.0000000'];
        yield 'an import undone' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $imported = StockMovement::receipt($p, $site, '5', null, $at, null, '20');
            $imported->importedBy(Uuid::v7());

            return [$imported, StockMovement::reversal($imported, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, $at)];
        }, null];
        yield 'an imported count below what was there, undone' => [static function (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array {
            $counted = StockMovement::count($p, $site, '6', '10', null, $at);
            $counted->importedBy(Uuid::v7());

            return [$counted, StockMovement::reversal($counted, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, $at)];
        }, null];
        yield 'a loss that stands' => [static fn (Product $p, StockLocation $site, StockLocation $rack, \DateTimeImmutable $at): array => [StockMovement::loss($p, $site, '4', StockLossReason::Broken, null, null, $at)], '-12.0000000'];
    }

    /** Entered in the order they came, the costs would have ended at the last receipt's: a late one does not go back. */
    public function testACostEnteredLateDoesNotPutTheProductBackBeforeALaterReceiptsCost(): void
    {
        $this->mode('last');
        $vice = $this->product('ART-003', '5');
        $first = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, costToComplete: true);
        $this->clock->sleep(60);
        $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, unitCost: '12');
        self::assertSame('12.0000', $vice->getDetails()->costPrice);

        $this->keep->enterCost($this->company, $first->getId(), '8', null, null);

        self::assertSame('12.0000', $vice->getDetails()->costPrice, 'the last receipt cost 12');
        self::assertSame('8.0000', $first->getUnitCost());
    }

    /** Read again before its product's stock is held, a receipt could take the cost somebody enters while this one waits. */
    public function testAReceiptIsReadAgainForItsCostOnlyOnceItsProductsStockIsHeld(): void
    {
        $receipt = $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, costToComplete: true);
        $already = \count($this->movements->calls);

        $this->keep->enterCost($this->company, $receipt->getId(), '8', null, null);

        self::assertSame(['lockValue '.$this->laptop->getId()->toRfc4122(), 'readAgain '.$receipt->getId()->toRfc4122()], \array_slice($this->movements->calls, $already, 2));
    }

    /** Taken back by somebody else while the cost waited for the stock: it left at the worth it had, and keeps it. */
    public function testAReceiptTakenBackWhileItsCostWaitedForTheStockTakesNone(): void
    {
        $this->mode('average');
        $vice = $this->product('ART-003', '5');
        $receipt = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, costToComplete: true);
        $this->movements->whileWaitingForALock = fn () => $this->movements->save(StockMovement::takenBack($receipt, null, new \DateTimeImmutable('2026-09-15 10:00:00')));

        try {
            $this->keep->enterCost($this->company, $receipt->getId(), '8', null, null);
            self::fail('a receipt taken back took a cost');
        } catch (StockMovementCostKnown $refused) {
            self::assertSame('receipt_taken_back', $refused->reason, 'nobody entered its cost: it left');
        }

        self::assertSame('5.0000', $receipt->getUnitCost());
        self::assertCount(2, $this->movements->movements, 'nothing is booked to the cost of sales');
    }

    /** A receipt from before, taken back since: its own goods left at their own cost, none of this one's were sold. */
    public function testAnEarlierReceiptTakenBackSinceIsNoSaleWhenALateCostIsSplit(): void
    {
        $this->mode('average');
        $vice = $this->product('ART-003', '5');
        $earlier = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, null, '5');
        $receipt = $this->keep->receive($this->company, $vice->getId(), $this->site->getId(), '10', null, costToComplete: true);
        $this->movements->save(StockMovement::takenBack($earlier, null, new \DateTimeImmutable('2026-09-15 10:00:00')));

        $this->keep->enterCost($this->company, $receipt->getId(), '8', null, null);

        self::assertSame('8.0000', $this->movements->averageCostOf($vice));
    }

    public function testAReceiptSplitOverSeveralPlacesMovesTheCostOnceFromTheWholeOfIt(): void
    {
        // One receipt put away on two shelves is one arrival of goods: the cost moves once, to the average with all of
        // it on the shelf, and the history keeps no figure from halfway through the put-away (audit 2026-10-06, E-12).
        $this->mode('average');
        $rack = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Rack, 'R1', 'Rack 1', new \DateTimeImmutable('2026-09-15 08:00:00'));
        $this->locations->save($rack);
        $this->keep->receive($this->company, $this->laptop->getId(), $this->site->getId(), '10', null, null, '1000');
        $before = \count($this->history->changes);

        $written = $this->keep->receiveSplit($this->company, $this->laptop->getId(), [
            ['locationId' => $this->site->getId(), 'quantity' => '5'],
            ['locationId' => $rack->getId(), 'quantity' => '5'],
        ], null, null, '1400');

        self::assertSame('1200.0000', $this->laptop->getDetails()->costPrice, '(10 x 1000 + 10 x 1400) over 20');
        self::assertCount($before + 1, $this->history->changes, 'one move of the cost for one receipt, not one per shelf');
        $moved = $this->history->changes[$before];
        self::assertSame(['1000.0000', '1200.0000'], [$moved->getOldCost(), $moved->getNewCost()]);
        self::assertTrue($written[1]->getId()->equals($moved->getSourceId()), 'the history names the part that completed the receipt');
    }

    protected function setUp(): void
    {
        $clock = $this->clock = new MockClock('2026-09-15 09:00:00');
        $now = $clock->now();
        $movements = $this->movements = new InMemoryStockMovements();
        $products = $this->products = new InMemoryProducts();
        $this->settings = new InMemorySettings();
        $transactions = new FakeTransactions();
        $movements->transactions = $transactions;
        $lots = new InMemoryStockLots();
        $lots->transactions = $transactions;
        $locations = $this->locations = new InMemoryStockLocations();
        $establishments = new InMemoryEstablishments();
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $main = Establishment::create($this->company, '000', 'Siège', true, $now);
        $establishments->save($main);
        $audit = new InMemoryAuditTrail($transactions);
        $this->site = new ManageStockLocations($locations, $movements, $establishments, $audit, $clock, $transactions, new InMemoryRecordVersions())->defaultOf($main);
        $piece = Unit::create($this->company, 'C62', 'Pièce', 0, 1, $now);
        $this->laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '1250', '1000'), $piece, null, [], $now);
        $products->save($this->laptop);
        $this->settings->save(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $read = new ReadSetting(new ResolveSettings(new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new StockCostSettings(), new ProductPriceSettings()]), $this->settings));
        $this->history = new InMemoryProductCostChanges();
        $this->keep = new KeepStock($movements, $lots, $locations, $products, $read, $transactions, $clock, new RecordingLiveChanges($transactions), new GoodsGoneSince($movements, new NoIssuedInvoices(), new NoSourceDeliveryNotes()), null, new ProductCostOnReceipt(new ChangeProductCost($products, $this->history, $audit, $clock, $transactions, new PriceOnCostMove($read, ShippedFiscalPresets::scales(), new InMemoryEffects())), $this->history));
    }

    private function product(string $reference, string $costPrice): Product
    {
        $product = Product::create($this->company, $reference, new ProductDetails($reference, null, ProductKind::Goods, '20', $costPrice), $this->laptop->getUnit(), null, [], new \DateTimeImmutable('2026-09-15 07:00:00'));
        $this->products->save($product);

        return $product;
    }

    private function mode(string $mode): void
    {
        $this->settings->save(new Setting(SettingAddress::company($this->company), StockCostSettings::COST_ON_RECEIVE, $mode, new \DateTimeImmutable()));
    }
}
