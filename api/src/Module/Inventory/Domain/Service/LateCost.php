<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Service;

use App\Module\Inventory\Domain\ValueObject\LaterMovement;
use BcMath\Number;

/**
 * A receipt's real cost entered after some of its goods have left (docs/SPEC.md § 7, the B-F4 ruling): the difference
 * it makes is split between the stock still there and the cost of the sales made since. At a weighted average every
 * unit leaving takes its share of the whole stock, so the stock as it stood right after the receipt keeps, after each
 * movement out, the part that movement did not take; later arrivals add to the stock without taking any of it back.
 * What was taken back never went: a movement taking others back gives back the share they took, or as much of it as it
 * takes back of them, and one taking an arrival back leaves at that arrival's own cost, so it takes no share.
 */
final class LateCost
{
    private const int SCALE = 12;

    /**
     * @param numeric-string      $difference what entering the cost changed the receipt's value by
     * @param numeric-string      $stockAfter the valued quantity right after the receipt
     * @param list<LaterMovement> $since      the valued movements since, in order, moves left out
     *
     * @return numeric-string|null what went with the goods gone, seven decimals, to take off the stock; null when nothing did
     */
    public static function soldShare(string $difference, string $stockAfter, array $since): ?string
    {
        $none = new Number('0');
        $stock = new Number($stockAfter);
        $kept = 1 === $stock->compare(0) ? new Number('1') : $none;
        $changed = [];
        foreach ($since as $later) {
            $before = $kept;
            $after = $stock->add($later->quantity);
            $leaves = -1 === new Number($later->quantity)->compare(0);
            if (null !== $later->takesBack) {
                $kept = $kept->sub(self::share($later, $changed));
                // Nothing left holds nothing of the difference.
                if ($leaves && 1 !== $after->compare(0)) {
                    $kept = $none;
                }
            } elseif ($leaves) {
                $kept = 1 === $after->compare(0) ? $kept->mul($after->div($stock, self::SCALE)) : $none;
            } elseif (1 !== $stock->compare(0)) {
                // Goods lifting a shortfall come at their own cost: what the missing ones were worth is forgotten.
                $kept = $none;
            }
            $changed[] = $kept->sub($before);
            $stock = $after;
        }
        if (1 !== $stock->compare(0)) {
            $kept = $none;
        }
        $sold = new Number($difference)->mul(new Number('1')->sub($kept))->round(7);
        if (0 === $sold->compare(0)) {
            return null;
        }

        return new Number('0.0000000')->add($sold)->value;
    }

    /**
     * What the movements it takes back did to the part kept, as much of it as it takes back of them.
     *
     * @param list<Number> $changed what each movement so far did to the part kept
     */
    private static function share(LaterMovement $later, array $changed): Number
    {
        $done = new Number('0');
        foreach ($later->takesBack ?? [] as $index) {
            $done = $done->add($changed[$index]);
        }
        $back = new Number($later->quantity);
        $back = -1 === $back->compare(0) ? $back->mul(-1) : $back;
        $of = new Number($later->of ?? '0');

        return 1 === $of->compare($back) ? $done->mul($back->div($of, self::SCALE)) : $done;
    }
}
