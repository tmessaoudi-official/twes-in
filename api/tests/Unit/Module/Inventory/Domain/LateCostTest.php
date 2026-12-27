<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Domain;

use App\Module\Inventory\Domain\Service\LateCost;
use App\Module\Inventory\Domain\ValueObject\LaterMovement;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use PHPUnit\Framework\TestCase;

/** A late receipt cost split between the stock left and the sales since (docs/SPEC.md § 7, the B-F4 ruling). */
final class LateCostTest extends TestCase
{
    public function testHalfTheStockGoneTakesHalfTheDifference(): void
    {
        self::assertSame('15.0000000', LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('-5.000')]));
    }

    public function testALaterArrivalTakesNothingBackAndASaleAfterItTakesItsShareOfTheWholeStock(): void
    {
        // 10 after the receipt; 5 sold (half kept); 10 more arrive (15 on hand); 3 sold, a fifth of 15: 0.5 x 0.8 = 0.4 kept.
        self::assertSame('18.0000000', LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('-5.000'), LaterMovement::ofItsOwn('10.000'), LaterMovement::ofItsOwn('-3.000')]));
    }

    public function testACostEnteredBelowTheProvisionalOneGivesBackWhatTheSalesOverstated(): void
    {
        self::assertSame('-15.0000000', LateCost::soldShare('-30', '10.000', [LaterMovement::ofItsOwn('-5.000')]));
    }

    public function testNothingGoneIsNothingToBookAndEverythingGoneIsTheWholeDifference(): void
    {
        self::assertNull(LateCost::soldShare('30', '10.000', []));
        self::assertNull(LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('4.000')]));
        self::assertSame('30.0000000', LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('-10.000'), LaterMovement::ofItsOwn('6.000')]));
        self::assertSame('30.0000000', LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('-12.000')]), 'more out than was there: all of it went');
        self::assertSame('30.0000000', LateCost::soldShare('30', '0.000', []), 'a receipt that only filled a shortfall was sold before it came');
    }

    public function testGoodsThatCameBackGiveBackTheShareTheyTook(): void
    {
        $sale = LaterMovement::ofItsOwn('-5.000');
        self::assertNull(LateCost::soldShare('30', '10.000', [$sale, LaterMovement::takingBack('5.000', [0], '5.000')]));
        self::assertSame('9.0000000', LateCost::soldShare('30', '10.000', [$sale, LaterMovement::takingBack('2.000', [0], '5.000')]), 'three of the five stayed sold');
        self::assertNull(LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('-12.000'), LaterMovement::takingBack('12.000', [0], '12.000')]), 'more than there was, all back');
        self::assertSame('15.0000000', LateCost::soldShare('30', '10.000', [$sale, LaterMovement::takingBack('5.000', [0], '5.000'), LaterMovement::takingBack('-5.000', [1], '5.000')]), 'gone, back and gone again');
    }

    public function testAnArrivalTakenBackLeavesAtItsOwnCostAndTakesNoShare(): void
    {
        self::assertNull(LateCost::soldShare('30', '10.000', [LaterMovement::ofItsOwn('5.000'), LaterMovement::takingBack('-5.000', [0], '5.000')]));
        self::assertNull(LateCost::soldShare('30', '20.000', [LaterMovement::takingBack('-10.000', [], '10.000')]), 'one from before the receipt');
        self::assertSame('30.0000000', LateCost::soldShare('30', '20.000', [LaterMovement::ofItsOwn('-10.000'), LaterMovement::takingBack('-10.000', [], '10.000'), LaterMovement::ofItsOwn('4.000')]), 'nothing left holds nothing');
    }

    public function testGoodsBackBelowNothingHoldNothingUntilTheStockIsThere(): void
    {
        $sale = LaterMovement::ofItsOwn('-15.000');
        self::assertSame('30.0000000', LateCost::soldShare('30', '10.000', [$sale, LaterMovement::takingBack('3.000', [0], '15.000')]));
        self::assertSame('30.0000000', LateCost::soldShare('30', '10.000', [$sale, LaterMovement::takingBack('3.000', [0], '15.000'), LaterMovement::ofItsOwn('10.000')]));
    }

    /** 10 at 10, then 10 typed at 100 by mistake; what left meanwhile left at the wrong average. */
    public function testAReceiptTakenBackGivesTheGoodsLeftBackWhatTheGoodsGoneTookOfItsCost(): void
    {
        $before = new RunningValue('10.000', '100.0000000');
        self::assertNull(LateCost::takenBackShare('1000', '10.000', $before, new RunningValue('20.000', '1100.0000000'), []), 'nothing gone');
        // 5 gone at 55 take 275 where they were worth 50: 225 goes back, and 825 - 1000 + 225 = 50 for the 5 left.
        self::assertSame('225.0000000', LateCost::takenBackShare('1000', '10.000', $before, new RunningValue('15.000', '825.0000000'), [LaterMovement::ofItsOwn('-5.000')]));
        self::assertSame('450.0000000', LateCost::takenBackShare('1000', '10.000', $before, new RunningValue('10.000', '550.0000000'), [LaterMovement::ofItsOwn('-10.000')]), 'nothing left is worth nothing');
        self::assertSame('5.0000000', LateCost::takenBackShare('120', '10.000', $before, new RunningValue('15.000', '165.0000000'), [LaterMovement::ofItsOwn('-5.000')]), 'a small mistake, the same way');
        self::assertSame('-22.5000000', LateCost::takenBackShare('10', '10.000', $before, new RunningValue('15.000', '82.5000000'), [LaterMovement::ofItsOwn('-5.000')]), 'typed too low: the goods left were overstated');
    }

    /** With nothing before it, or too little, the goods gone would have left at what the goods that came since cost. */
    public function testAReceiptTheStockWouldHaveRunShortWithoutLeavesTheGoodsAtWhatTheyCost(): void
    {
        self::assertSame('450.0000000', LateCost::takenBackShare('1000', '10.000', new RunningValue('0.000', '0.0000000'), new RunningValue('15.000', '600.0000000'), [LaterMovement::ofItsOwn('-5.000'), LaterMovement::ofItsOwn('10.000')]), '600 - 1000 + 450 = 50 for 5 at 10');
        self::assertNull(LateCost::takenBackShare('1000', '10.000', new RunningValue('0.000', '0.0000000'), new RunningValue('0.000', '0.0000000'), [LaterMovement::ofItsOwn('-10.000')]), 'nothing to weigh it by');
    }

    public function testAnArrivalTakenBackSinceCountsAsNeverCome(): void
    {
        // 20 after the receipt, 10 more came, 6 left, the 10 went back: 6 of 20 left, not 6 of 30.
        self::assertSame('9.0000000', LateCost::soldShare('30', '20.000', [LaterMovement::ofItsOwn('10.000'), LaterMovement::ofItsOwn('-6.000'), LaterMovement::takingBack('-10.000', [0], '10.000')]));
    }
}
