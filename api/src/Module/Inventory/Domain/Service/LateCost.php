<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Service;

use App\Module\Inventory\Domain\ValueObject\LaterMovement;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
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
        $sold = new Number($difference)->mul(new Number('1')->sub(self::kept($stockAfter, $since)))->round(7);
        if (0 === $sold->compare(0)) {
            return null;
        }

        return new Number('0.0000000')->add($sold)->value;
    }

    /**
     * A receipt taken back after some of its goods had left: they left at an average its cost had moved, so the part of
     * that cost they took goes back on the stock with the receipt, which leaves at its own cost whole. What stays is then
     * worth what it would be had the receipt never been: the goods gone left at the average there was before it, or, where
     * the stock would have run short without it, at what the goods left are themselves worth.
     *
     * @param numeric-string      $value    what the receipt brought in worth
     * @param numeric-string      $quantity what it brought in
     * @param RunningValue        $before   the stock right before it
     * @param RunningValue        $now      the stock as it stands, the receipt still in it
     * @param list<LaterMovement> $since    the valued movements since, in order, moves left out
     *
     * @return numeric-string|null what to put back on the stock's value, seven decimals, signed; null when nothing is
     */
    public static function takenBackShare(string $value, string $quantity, RunningValue $before, RunningValue $now, array $since): ?string
    {
        $kept = self::kept(new Number($before->quantity)->add($quantity)->value, $since);
        $gone = new Number('1')->sub($kept);
        if (0 === $gone->compare(0)) {
            return null;
        }
        $lowest = $running = new Number($before->quantity);
        foreach (self::standing($since) as $later) {
            $running = $running->add($later->quantity);
            $lowest = -1 === $running->compare($lowest) ? $running : $lowest;
        }
        $left = new Number($now->quantity)->sub($quantity);
        $shared = $left->add($gone->mul($quantity));
        $unit = match (true) {
            1 === new Number($before->quantity)->compare(0) && -1 !== $lowest->compare(0) => new Number($before->amount)->div($before->quantity, self::SCALE),
            1 === $shared->compare(0) => new Number($now->amount)->sub($kept->mul($value))->div($shared, self::SCALE),
            default => null,
        };
        if (null === $unit) {
            return null;
        }
        $back = $gone->mul(new Number($value)->sub(new Number($quantity)->mul($unit)))->round(7);

        return 0 === $back->compare(0) ? null : new Number('0.0000000')->add($back)->value;
    }

    /**
     * The part of the stock as it stood right after a receipt that is still there.
     *
     * @param numeric-string      $stockAfter
     * @param list<LaterMovement> $since
     */
    private static function kept(string $stockAfter, array $since): Number
    {
        $since = self::standing($since);
        $none = new Number('0');
        $stock = new Number($stockAfter);
        $kept = 1 === $stock->compare(0) ? new Number('1') : $none;
        $changed = [];
        foreach ($since as $index => $later) {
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
            $changed[$index] = $kept->sub($before);
            $stock = $after;
        }
        if (1 !== $stock->compare(0)) {
            $kept = $none;
        }

        return $kept;
    }

    /**
     * The movements since, without the arrivals taken back whole and what took them back: the goods gone meanwhile were
     * given back their part of such an arrival's cost, so they left as if it had never come.
     *
     * @param list<LaterMovement> $since
     *
     * @return array<int, LaterMovement> each at its place in the list, which the others name it by
     */
    private static function standing(array $since): array
    {
        $standing = $since;
        foreach ($since as $index => $later) {
            $taken = null === $later->takesBack || 1 !== \count($later->takesBack) ? null : $later->takesBack[0];
            $of = null === $taken ? null : $since[$taken];
            if (null !== $of && null === $of->takesBack && 1 === new Number($of->quantity)->compare(0) && 0 === new Number($of->quantity)->add($later->quantity)->compare(0)) {
                unset($standing[$taken], $standing[$index]);
            }
        }

        return $standing;
    }

    /**
     * What the movements it takes back did to the part kept, as much of it as it takes back of them.
     *
     * @param array<int, Number> $changed what each movement so far did to the part kept
     */
    private static function share(LaterMovement $later, array $changed): Number
    {
        $done = new Number('0');
        foreach ($later->takesBack ?? [] as $index) {
            $done = $done->add($changed[$index] ?? '0');
        }
        $back = new Number($later->quantity);
        $back = -1 === $back->compare(0) ? $back->mul(-1) : $back;
        $of = new Number($later->of ?? '0');

        return 1 === $of->compare($back) ? $done->mul($back->div($of, self::SCALE)) : $done;
    }
}
