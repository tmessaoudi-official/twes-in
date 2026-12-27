<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Domain;

use App\Fiscal\Domain\Model\Unit;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class StockLotTest extends TestCase
{
    private \DateTimeImmutable $now;
    private Product $glue;
    private Product $screws;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-09-23 09:00:00');
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $piece = Unit::create($company, 'C62', 'Pièce', 0, 1, $this->now);
        $this->glue = Product::create($company, 'COL-01', new ProductDetails('Colle', null, ProductKind::Goods, '12'), $piece, null, [], $this->now);
        $this->glue->track(ProductTracking::Lot, $this->now);
        $this->screws = Product::create($company, 'VIS-01', new ProductDetails('Vis', null, ProductKind::Goods, '1'), $piece, null, [], $this->now);
    }

    public function testALotIsOpenedForATrackedProductUnderItsCodeAndUseByDate(): void
    {
        $lot = StockLot::open($this->glue, ' L2609-A ', new \DateTimeImmutable('2027-03-31'), $this->now);

        self::assertSame([$this->glue, $this->glue->getCompany(), 'L2609-A', '2027-03-31', $this->now], [$lot->getProduct(), $lot->getCompany(), $lot->getCode(), $lot->getExpiresOn()?->format('Y-m-d'), $lot->getCreatedAt()]);
        self::assertNull(StockLot::open($this->glue, 'L2', null, $this->now)->getExpiresOn());
    }

    public function testAProductTrackingNothingHasNoLot(): void
    {
        $this->expectExceptionObject(new InvalidStockMovement('lot', 'The product VIS-01 is not tracked by lot or serial number: its stock names no lot.'));

        StockLot::open($this->screws, 'L1', null, $this->now);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'a space inside' => ['L 1'];
        yield 'forty-one characters' => [str_repeat('A', 41)];
        yield 'a group separator' => ["L1\x1D17"];
        yield 'an accent' => ['LOTÉ'];
    }

    #[DataProvider('refusedCodes')]
    public function testACodeIsOneToFortyPrintableCharactersWithoutSpace(string $code): void
    {
        try {
            StockLot::open($this->glue, $code, null, $this->now);
            self::fail('The code was accepted.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('lotCode', $refused->field);
        }
        self::assertSame(str_repeat('A', 40), StockLot::open($this->glue, str_repeat('A', 40), null, $this->now)->getCode());
    }

    public function testADateFillsALotWithoutOneAndMustAgreeWithALotThatHasOne(): void
    {
        $undated = StockLot::open($this->glue, 'L1', null, $this->now);
        self::assertFalse($undated->dated(null));
        self::assertTrue($undated->dated(new \DateTimeImmutable('2027-01-31')));
        self::assertSame('2027-01-31', $undated->getExpiresOn()?->format('Y-m-d'));
        self::assertFalse($undated->dated(new \DateTimeImmutable('2027-01-31 18:00')), 'the same day is the same date');
        self::assertFalse($undated->dated(null), 'saying nothing keeps the date');

        try {
            $undated->dated(new \DateTimeImmutable('2027-02-28'));
            self::fail('A second date was accepted.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('lotExpiresOn', $refused->field);
            self::assertStringContainsString('2027-01-31', $refused->getMessage());
        }
        self::assertSame('2027-01-31', $undated->getExpiresOn()->format('Y-m-d'));
    }

    public function testADateTypedWrongIsCorrectedAndAReleaseGoesOnceTheLotIsInDateAgain(): void
    {
        $today = new \DateTimeImmutable('2026-09-23');
        $lot = StockLot::open($this->glue, 'L1', new \DateTimeImmutable('2026-09-20'), $this->now);
        $lot->release(Uuid::v7(), $this->now, $today);

        self::assertFalse($lot->correctDate(new \DateTimeImmutable('2026-09-20 18:00'), $today), 'the same day corrects nothing');
        self::assertTrue($lot->correctDate(new \DateTimeImmutable('2026-09-10'), $today));
        self::assertNotNull($lot->getReleasedAt(), 'still expired, what a person decided of its goods holds');

        self::assertTrue($lot->correctDate(new \DateTimeImmutable('2026-09-23'), $today), 'good through its last day');
        self::assertSame(['2026-09-23', null, null], [$lot->getExpiresOn()?->format('Y-m-d'), $lot->getReleasedAt(), $lot->getReleasedBy()]);
        self::assertFalse($lot->deliverableOn(new \DateTimeImmutable('2026-09-24')), 'and it expires on its own day, unreleased');

        $lot->release(Uuid::v7(), $this->now, new \DateTimeImmutable('2026-09-24'));
        self::assertTrue($lot->correctDate(null, new \DateTimeImmutable('2026-09-24')), 'goods that carry no date');
        self::assertSame([null, null], [$lot->getExpiresOn(), $lot->getReleasedAt()]);
        self::assertTrue($lot->correctDate(new \DateTimeImmutable('2027-01-31'), $today), 'a date given to a lot without one');
    }

    public function testAnExpiredLotLeavesOnlyOnceSomeoneReleasesIt(): void
    {
        $lot = StockLot::open($this->glue, 'L1', new \DateTimeImmutable('2026-09-20'), $this->now);
        $actor = Uuid::v7();

        self::assertTrue($lot->deliverableOn(new \DateTimeImmutable('2026-09-20')), 'used by the 20th: good through the 20th');
        self::assertFalse($lot->deliverableOn(new \DateTimeImmutable('2026-09-21')));
        self::assertTrue(StockLot::open($this->glue, 'L2', null, $this->now)->deliverableOn(new \DateTimeImmutable('2099-01-01')), 'a lot without a date never expires');

        try {
            $lot->release($actor, new \DateTimeImmutable('2026-09-20 23:30:00', new \DateTimeZone('UTC')), new \DateTimeImmutable('2026-09-20'));
            self::fail('A lot was released on its last day.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('lot_in_date', $refused->reason);
        }
        // Half past eleven at night in Tunis: judged on the company's day, kept as the moment it was.
        $now = new \DateTimeImmutable('2026-09-23 22:30:00', new \DateTimeZone('UTC'));
        self::assertTrue($lot->release($actor, $now, $now->setTimezone(new \DateTimeZone('Africa/Tunis'))));
        self::assertTrue($lot->deliverableOn(new \DateTimeImmutable('2026-09-23')));
        self::assertSame([$actor, '2026-09-23 22:30:00'], [$lot->getReleasedBy(), $lot->getReleasedAt()?->format('Y-m-d H:i:s')]);
        self::assertFalse($lot->release(Uuid::v7(), $now, new \DateTimeImmutable('2026-09-24')), 'released once, by whoever did');
        self::assertSame($actor, $lot->getReleasedBy());

        $good = StockLot::open($this->glue, 'L3', new \DateTimeImmutable('2027-01-31'), $this->now);
        try {
            $good->release($actor, $now, new \DateTimeImmutable('2026-09-23'));
            self::fail('A lot still in date was released.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('lot', $refused->field);
        }
        self::assertNull($good->getReleasedAt());
    }
}
