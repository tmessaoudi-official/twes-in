<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Quotes;

use App\Fiscal\Domain\Calculation\Decimal;
use BcMath\Number;

/**
 * What a part of a line gives of the amount taken off the whole line. The parts share it by quantity: each gives what is
 * due once its quantity is counted, less what the parts before it gave, rounded to the currency, and the one completing
 * the line gives what is left. No part gives more than it comes to itself, which rounding would otherwise ask of a
 * discount close to its line's price; what it could not give waits for the parts after it.
 */
final readonly class DiscountShare
{
    private function __construct()
    {
    }

    /**
     * @param Number $whole     what is taken off the whole line
     * @param Number $ordered   the whole line's quantity
     * @param Number $before    the quantity of the parts already counted
     * @param Number $given     what those parts give
     * @param string $quantity  this part's own
     * @param string $unitPrice net, the same for every part
     */
    public static function of(Number $whole, Number $ordered, Number $before, Number $given, string $quantity, string $unitPrice, int $scale): Number
    {
        $comesTo = static fn (Number $counted): Number => Decimal::round($counted->mul(Decimal::of($unitPrice), Decimal::WORKING_SCALE), $scale);
        $counted = $before->add(Decimal::of($quantity));
        $due = $counted->compare($ordered) >= 0 ? $whole : Decimal::round($whole->mul($counted, Decimal::WORKING_SCALE)->div($ordered, Decimal::WORKING_SCALE), $scale);
        $share = self::least(self::least($due, $comesTo($counted))->sub($given), $comesTo(Decimal::of($quantity)));

        return $share->compare(0) > 0 ? $share : Decimal::zero();
    }

    private static function least(Number $one, Number $other): Number
    {
        return $one->compare($other) <= 0 ? $one : $other;
    }
}
