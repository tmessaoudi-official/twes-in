<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Domain;

use App\Fiscal\Domain\Model\Unit;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMovementResource;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class StockMovementTest extends TestCase
{
    private \DateTimeImmutable $now;
    private Company $company;
    private StockLocation $site;
    private Product $laptop;
    private Product $flour;
    private Product $support;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-09-15 09:00:00');
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->site = StockLocation::defaultOf(Establishment::create($this->company, '000', 'Siège', true, $this->now), $this->now);
        $piece = Unit::create($this->company, 'C62', 'Pièce', 0, 1, $this->now);
        $kilogram = Unit::create($this->company, 'KGM', 'Kilogramme', 3, 2, $this->now);
        $this->laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '1250'), $piece, null, [], $this->now);
        $this->flour = Product::create($this->company, 'ART-002', new ProductDetails('Farine', null, ProductKind::Goods, '2'), $kilogram, null, [], $this->now);
        $this->support = Product::create($this->company, 'SRV-001', new ProductDetails('Assistance', null, ProductKind::Service, '50'), $piece, null, [], $this->now);
    }

    public function testAReceiptCarriesItsCostAtFourDecimalsAndRefusesWhatIsNotAnAmount(): void
    {
        self::assertSame('12.5000', StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, null, '12.5')->getUnitCost());
        self::assertNull(StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now)->getUnitCost());

        foreach (['-1', '1.23456', 'abc', ''] as $cost) {
            try {
                StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, null, $cost);
                self::fail(\sprintf('The cost "%s" was accepted.', $cost));
            } catch (InvalidStockMovement $refused) {
                self::assertSame('unitCost', $refused->field);
            }
        }
    }

    public function testValuingNeverChangesACostAMovementAlreadyHasAndAReturnKeepsTheCostItLeftAt(): void
    {
        $receipt = StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, null, '10');
        $receipt->valuedAt('99.0000');
        self::assertSame('10.0000', $receipt->getUnitCost());

        $delivery = StockMovement::delivery($this->laptop, $this->site, '1', Uuid::v7(), $this->now);
        $delivery->valuedAt('7.0000');
        self::assertSame('7.0000', StockMovement::returnOfNote([$delivery], $this->now)->getUnitCost());
    }

    public function testAReceiptRemembersWhetherItsCostWasTypedAndValuingNeverMakesAnAverageLookTyped(): void
    {
        $typed = StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, null, '10');
        $untyped = StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now);
        $untyped->valuedAt('99.0000');

        self::assertSame([true, false, false], [$typed->isCostTyped(), $untyped->isCostTyped(), StockMovement::delivery($this->laptop, $this->site, '1', Uuid::v7(), $this->now)->isCostTyped()]);
        self::assertSame('99.0000', $untyped->getUnitCost(), 'it is valued, and it still is not a price somebody typed');
    }

    public function testEveryMovementOfATrackedProductNamesItsLotAndOfAnUntrackedOneNone(): void
    {
        $this->laptop->track(ProductTracking::Lot, $this->now);
        $lot = StockLot::open($this->laptop, 'L1', null, $this->now);
        $shelf = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Zone, 'Z1', 'Zone', $this->now);

        self::assertSame($lot, StockMovement::receipt($this->laptop, $this->site, '2', null, $this->now, $lot)->getLot());
        self::assertSame($lot, StockMovement::count($this->laptop, $this->site, '1', '2.000', null, $this->now, $lot)->getLot());
        [$out, $in] = StockMovement::move($this->laptop, $this->site, $shelf, '1', null, $this->now, $lot);
        self::assertSame([$lot, $lot], [$out->getLot(), $in->getLot()]);
        self::assertNull(StockMovement::receipt($this->flour, $this->site, '2', null, $this->now)->getLot());

        $flourLot = StockLot::open(self::tracked($this->flour, $this->now), 'F1', null, $this->now);
        $this->flour->track(ProductTracking::None, $this->now);
        foreach ([
            'a tracked product without its lot' => fn () => StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now),
            'a count of it without its lot' => fn () => StockMovement::count($this->laptop, $this->site, '1', '0', null, $this->now),
            'a move of it without its lot' => fn () => StockMovement::move($this->laptop, $this->site, $shelf, '1', null, $this->now),
            'a delivery of it without its lot' => fn () => StockMovement::delivery($this->laptop, $this->site, '1', Uuid::v7(), $this->now),
            'an untracked product with a lot' => fn () => StockMovement::receipt($this->flour, $this->site, '1', null, $this->now, $flourLot),
            'another product\'s lot' => fn () => StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, $flourLot),
        ] as $case => $movement) {
            try {
                $movement();
                self::fail(\sprintf('%s was accepted.', $case));
            } catch (InvalidStockMovement $refused) {
                self::assertSame('lot', $refused->field, $case);
            }
        }
    }

    public function testASerialNumberMovesOnePieceAtATime(): void
    {
        $this->laptop->track(ProductTracking::Serial, $this->now);
        $serial = StockLot::open($this->laptop, 'SN-0001', null, $this->now);
        $shelf = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Zone, 'Z1', 'Zone', $this->now);

        self::assertSame('1.000', StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now, $serial)->getQuantity());
        self::assertSame('-1.000', StockMovement::count($this->laptop, $this->site, '0', '1.000', null, $this->now, $serial)->getQuantity());
        self::assertSame('1.000', StockMovement::move($this->laptop, $this->site, $shelf, '1', null, $this->now, $serial)[1]->getQuantity());
        foreach ([
            'two pieces received' => fn () => StockMovement::receipt($this->laptop, $this->site, '2', null, $this->now, $serial),
            'two pieces counted' => fn () => StockMovement::count($this->laptop, $this->site, '2', '1.000', null, $this->now, $serial),
            'two pieces moved' => fn () => StockMovement::move($this->laptop, $this->site, $shelf, '2', null, $this->now, $serial),
        ] as $case => $movement) {
            try {
                $movement();
                self::fail(\sprintf('%s was accepted.', $case));
            } catch (InvalidStockMovement $refused) {
                self::assertSame('quantity', $refused->field, $case);
            }
        }
    }

    public function testADeliveryReturnedGoesBackToTheLotItCameFrom(): void
    {
        $this->laptop->track(ProductTracking::Lot, $this->now);
        $lot = StockLot::open($this->laptop, 'L1', null, $this->now);

        self::assertSame($lot, StockMovement::returnOfNote([StockMovement::delivery($this->laptop, $this->site, '1', Uuid::v7(), $this->now, $lot)], $this->now)->getLot());
    }

    private static function tracked(Product $product, \DateTimeImmutable $now): Product
    {
        $product->track(ProductTracking::Lot, $now);

        return $product;
    }

    public function testAReceiptAddsGoodsInTheProductsUnitRecordingWhoReceivedThem(): void
    {
        $actor = Uuid::v7();

        $received = StockMovement::receipt($this->laptop, $this->site, '12', $actor, $this->now);

        self::assertSame([StockMovementKind::In, '12.000', StockMovement::SOURCE_RECEIPT, null, $actor], [$received->getKind(), $received->getQuantity(), $received->getSourceType(), $received->getSourceId(), $received->getRecordedBy()]);
        self::assertSame([$this->laptop, $this->site, $this->now], [$received->getProduct(), $received->getLocation(), $received->getAt()]);
        self::assertSame('2.500', StockMovement::receipt($this->flour, $this->site, '2.5', null, $this->now)->getQuantity());
        self::assertSame('3.000', StockMovement::receipt($this->laptop, $this->site, '3.00', null, $this->now)->getQuantity(), 'trailing zeros are no finer than the unit');
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedReceipts(): iterable
    {
        yield 'nothing' => ['ART-001', '0'];
        yield 'a negative quantity' => ['ART-001', '-1'];
        yield 'half a piece' => ['ART-001', '1.5'];
        yield 'not a number' => ['ART-001', 'douze'];
        yield 'an empty quantity' => ['ART-001', ''];
        yield 'twelve integer digits' => ['ART-001', '100000000000'];
        yield 'four decimals of a kilogram' => ['ART-002', '1.2345'];
    }

    #[DataProvider('refusedReceipts')]
    public function testAReceiptOfNothingOrFinerThanItsUnitIsRefused(string $reference, string $quantity): void
    {
        $product = 'ART-001' === $reference ? $this->laptop : $this->flour;

        try {
            StockMovement::receipt($product, $this->site, $quantity, null, $this->now);
            self::fail('The receipt was accepted.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('quantity', $refused->field);
        }
    }

    public function testACountRecordsTheDifferenceFromTheStockItExpectedEvenNone(): void
    {
        $actor = Uuid::v7();

        $short = StockMovement::count($this->laptop, $this->site, '10', '12.000', $actor, $this->now);

        self::assertSame([StockMovementKind::Adjustment, '-2.000', StockMovement::SOURCE_COUNT, $actor], [$short->getKind(), $short->getQuantity(), $short->getSourceType(), $short->getRecordedBy()]);
        self::assertSame('0.000', StockMovement::count($this->laptop, $this->site, '12', '12.000', $actor, $this->now)->getQuantity());
        self::assertSame('1.250', StockMovement::count($this->flour, $this->site, '1.25', '0.000', $actor, $this->now)->getQuantity());
        self::assertSame('5.000', StockMovement::count($this->laptop, $this->site, '0', '-5.000', $actor, $this->now)->getQuantity(), 'a count of nothing sets a negative stock right');
        foreach (['0.5', '-1'] as $counted) {
            try {
                StockMovement::count($this->laptop, $this->site, $counted, '0.000', $actor, $this->now);
                self::fail(\sprintf('A count of %s pieces was accepted.', $counted));
            } catch (InvalidStockMovement $refused) {
                self::assertSame('quantity', $refused->field);
            }
        }
    }

    public function testADeliveryTakesGoodsOutAndItsReturnBringsTheSameBack(): void
    {
        $noteId = Uuid::v7();

        $out = StockMovement::delivery($this->laptop, $this->site, '3', $noteId, $this->now);
        $back = StockMovement::returnOfNote([$out], $this->now);

        self::assertSame([StockMovementKind::Out, '-3.000', StockMovement::SOURCE_DELIVERY_NOTE, $noteId, null], [$out->getKind(), $out->getQuantity(), $out->getSourceType(), $out->getSourceId(), $out->getRecordedBy()]);
        self::assertSame([StockMovementKind::In, '3.000', StockMovement::SOURCE_DELIVERY_NOTE, $noteId, $this->laptop, $this->site], [$back->getKind(), $back->getQuantity(), $back->getSourceType(), $back->getSourceId(), $back->getProduct(), $back->getLocation()]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Only what one delivery note took out is returned.');
        StockMovement::returnOfNote([StockMovement::receipt($this->laptop, $this->site, '1', null, $this->now)], $this->now);
    }

    public function testAReturnOfASaleGoesBackToItsLotAtItsCostAndNamesTheInvoiceItReverses(): void
    {
        $this->laptop->track(ProductTracking::Lot, $this->now);
        $lot = StockLot::open($this->laptop, 'L-07', null, $this->now);
        $invoiceId = Uuid::v7();
        $creditNoteId = Uuid::v7();
        $sale = StockMovement::sale($this->laptop, $this->site, '5', $invoiceId, $this->now, $lot);
        $sale->valuedAt('7.0000');

        $back = StockMovement::returnOfSales([$sale], '2', $creditNoteId, $invoiceId, $this->now);

        self::assertSame([StockMovementKind::In, '2.000', StockMovement::SOURCE_CREDIT_NOTE, $creditNoteId, $invoiceId], [$back->getKind(), $back->getQuantity(), $back->getSourceType(), $back->getSourceId(), $back->getReversesSourceId()]);
        self::assertSame([$this->laptop, $this->site, $lot, '7.0000', false], [$back->getProduct(), $back->getLocation(), $back->getLot(), $back->getUnitCost(), $back->isCostTyped()]);
        self::assertNull($sale->getReversesSourceId());
    }

    /** What a delivery note took out for an invoice is that invoice's sale too (docs/SPEC.md § 7, audit 2026-10-06 E-5). */
    public function testAReturnOverSeveralSalesIsWorthWhatTheyLeftAtWeighedByQuantityAndNamesTheInvoice(): void
    {
        $invoiceId = Uuid::v7();
        $noted = StockMovement::delivery($this->laptop, $this->site, '2', Uuid::v7(), $this->now);
        $noted->valuedAt('700.0000');
        $sold = StockMovement::sale($this->laptop, $this->site, '3', $invoiceId, $this->now);
        $sold->valuedAt('887.5000');
        $unvalued = StockMovement::delivery($this->laptop, $this->site, '1', Uuid::v7(), $this->now);

        $back = StockMovement::returnOfSales([$noted, $sold, $unvalued], '6', Uuid::v7(), $invoiceId, $this->now);

        self::assertSame(['6.000', '812.5000', $invoiceId], [$back->getQuantity(), $back->getUnitCost(), $back->getReversesSourceId()], 'what had no cost weighs nothing');
        $elsewhere = StockMovement::delivery($this->laptop, StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Zone, 'R1', 'Réserve', $this->now), '1', Uuid::v7(), $this->now);
        try {
            StockMovement::returnOfSales([$noted, $elsewhere], '1', Uuid::v7(), $invoiceId, $this->now);
            self::fail('Two places were returned to at once.');
        } catch (\LogicException $refused) {
            self::assertNotInstanceOf(InvalidStockMovement::class, $refused);
        }
    }

    public function testOnlyASaleIsReturnedAndNeverMoreThanItTook(): void
    {
        $sale = StockMovement::sale($this->laptop, $this->site, '5', Uuid::v7(), $this->now);

        foreach ([StockMovement::receipt($this->laptop, $this->site, '5', null, $this->now)] as $notASale) {
            try {
                StockMovement::returnOfSales([$notASale], '1', Uuid::v7(), Uuid::v7(), $this->now);
                self::fail('Something that is not a sale was returned.');
            } catch (\LogicException $refused) {
                self::assertNotInstanceOf(InvalidStockMovement::class, $refused, 'refused for what it is, not for its quantity');
            }
        }
        foreach (['6', '0', '-1', 'abc'] as $quantity) {
            try {
                StockMovement::returnOfSales([$sale], $quantity, Uuid::v7(), Uuid::v7(), $this->now);
                self::fail(\sprintf('A return of "%s" was accepted.', $quantity));
            } catch (InvalidStockMovement $refused) {
                self::assertSame('quantity', $refused->field);
            }
        }
    }

    public function testOnlyGoodsMoveAndOnlyInALocationOfTheirCompany(): void
    {
        $theirs = StockLocation::defaultOf(Establishment::create(new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()), '000', 'Globex', true, $this->now), $this->now);

        foreach ([[$this->support, $this->site, 'productId'], [$this->laptop, $theirs, 'locationId']] as [$product, $location, $field]) {
            try {
                StockMovement::receipt($product, $location, '1', null, $this->now);
                self::fail('The goods moved.');
            } catch (InvalidStockMovement $refused) {
                self::assertSame($field, $refused->field);
            }
        }
    }

    public function testAMoveTakesGoodsOutOfOneLocationAndIntoAnotherAsOneLinkedPair(): void
    {
        $actor = Uuid::v7();
        $rack = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Rack, 'R1', 'Rack 1', $this->now);

        [$out, $in] = StockMovement::move($this->laptop, $this->site, $rack, '4', $actor, $this->now);

        // One move id on both halves: that link is what lets the list show them as one move rather than two.
        self::assertNotNull($out->getSourceId());
        self::assertTrue($out->getSourceId()->equals($in->getSourceId() ?? Uuid::v7()));
        self::assertSame([StockMovementKind::Out, '-4.000', StockMovement::SOURCE_MOVE, $this->site, $actor], [$out->getKind(), $out->getQuantity(), $out->getSourceType(), $out->getLocation(), $out->getRecordedBy()]);
        self::assertSame([StockMovementKind::In, '4.000', StockMovement::SOURCE_MOVE, $rack, $actor], [$in->getKind(), $in->getQuantity(), $in->getSourceType(), $in->getLocation(), $in->getRecordedBy()]);
        self::assertSame([$this->now, $this->now], [$out->getAt(), $in->getAt()]);
    }

    public function testAMoveIsRefusedWhereItWouldMoveNothingOrLeaveItsEstablishment(): void
    {
        $rack = StockLocation::create($this->site->getEstablishment(), $this->site, StockLocationKind::Rack, 'R1', 'Rack 1', $this->now);
        $elsewhere = StockLocation::defaultOf(Establishment::create($this->company, '001', 'Dépôt', false, $this->now), $this->now);

        $refused = [
            // Goods already there have not moved, and a pair on one location would double-count on every level.
            'toLocationId' => [$this->site, $this->site],
            // "A move inside an establishment" (§ 7 2026-09-19 23:25); between them comes later, with a transport document.
            'toLocationId2' => [$this->site, $elsewhere],
        ];
        foreach ($refused as [$from, $to]) {
            try {
                StockMovement::move($this->laptop, $from, $to, '1', null, $this->now);
                self::fail('The move was allowed.');
            } catch (InvalidStockMovement $caught) {
                self::assertSame('toLocationId', $caught->field);
            }
        }

        // And a quantity of none is not a move: a count is what records "nothing here".
        try {
            StockMovement::move($this->laptop, $this->site, $rack, '0', null, $this->now);
            self::fail('Nothing moved, and it was allowed.');
        } catch (InvalidStockMovement $caught) {
            self::assertSame('quantity', $caught->field);
        }
    }

    public function testALossTakesGoodsOutWithItsReasonAndNoteAndAnswersToTheLossSource(): void
    {
        $loss = StockMovement::loss($this->flour, $this->site, '2.5', StockLossReason::Broken, '  dropped at the counter ', null, $this->now);

        self::assertSame(StockMovementKind::Out, $loss->getKind());
        self::assertSame('-2.500', $loss->getQuantity());
        self::assertSame(StockMovement::SOURCE_LOSS, $loss->getSourceType());
        self::assertSame(StockLossReason::Broken, $loss->getReason());
        self::assertSame('dropped at the counter', $loss->getNote());
        self::assertNull(StockMovement::loss($this->laptop, $this->site, '1', StockLossReason::Lost, '   ', null, $this->now)->getNote());
    }

    public function testALossIsRefusedForNothingForAWrongUnitForALongNoteAndForAServiceAndASerialLosesOnePiece(): void
    {
        $cases = [
            'quantity' => static fn (self $t) => StockMovement::loss($t->laptop, $t->site, '0', StockLossReason::Lost, null, null, $t->now),
            'quantity ' => static fn (self $t) => StockMovement::loss($t->laptop, $t->site, '1.5', StockLossReason::Lost, null, null, $t->now),
            'note' => static fn (self $t) => StockMovement::loss($t->laptop, $t->site, '1', StockLossReason::Lost, str_repeat('n', 501), null, $t->now),
            'productId' => static fn (self $t) => StockMovement::loss($t->support, $t->site, '1', StockLossReason::Lost, null, null, $t->now),
        ];
        foreach ($cases as $field => $make) {
            try {
                $make($this);
                self::fail("loss $field was accepted");
            } catch (InvalidStockMovement $refused) {
                self::assertSame(trim($field), $refused->field);
            }
        }

        $this->laptop->track(ProductTracking::Serial, $this->now);
        $serial = StockLot::open($this->laptop, 'SN1', null, $this->now);
        $this->expectException(InvalidStockMovement::class);
        StockMovement::loss($this->laptop, $this->site, '2', StockLossReason::Stolen, null, null, $this->now, $serial);
    }

    public function testTheReasonsTheApiListsAreTheReasonsALossKnows(): void
    {
        self::assertSame(\array_map(static fn (StockLossReason $reason) => $reason->value, StockLossReason::cases()), StockMovementResource::REASONS);
    }
}
