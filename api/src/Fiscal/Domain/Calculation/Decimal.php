<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Domain\Calculation;

use BcMath\Number;

/**
 * Decimal arithmetic at a currency's scale, on PHP's arbitrary-precision BcMath\Number: half-up rounding (ties away
 * from zero, so a negative tie on a credit note rounds down), flooring, and the largest-remainder allocation every
 * split in docs/spec/pricing-vectors.json uses. Floats never touch money.
 */
final class Decimal
{
    /** The precision of an exact intermediate: a 12-decimal rate times an amount, or a division, before rounding. */
    public const int WORKING_SCALE = 24;

    private const string SHAPE = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D';

    /** @throws InvalidDocument */
    public static function of(string $value): Number
    {
        return self::written($value) ?? throw new InvalidDocument(\sprintf('"%s" is not a decimal number.', $value));
    }

    /**
     * The number a text a person or a caller typed writes, null when it writes none. PHP's `is_numeric` is no such test:
     * it takes « 1e3 », « 1. » and « .5 », which no amount or quantity here is written as.
     */
    public static function written(string $value): ?Number
    {
        return 1 === preg_match(self::SHAPE, $value) && is_numeric($value) ? new Number($value) : null;
    }

    /** What a person typed as a number, or null when it is none the calculation reads: « ,5 », « 05 », « 1e3 ». */
    public static function tryOf(string $typed): ?Number
    {
        return 1 === preg_match(self::SHAPE, $typed) ? self::of($typed) : null;
    }

    /** What is left of a quantity others already took from: never less than nothing. */
    public static function atLeastZero(Number $value): Number
    {
        return $value->compare(0) < 0 ? self::zero() : $value;
    }

    public static function zero(): Number
    {
        return new Number(0);
    }

    public static function round(Number $value, int $scale): Number
    {
        return $value->round($scale, \RoundingMode::HalfAwayFromZero);
    }

    /** Toward negative infinity, so a negative share floors away from zero and allocation never overshoots. */
    public static function floor(Number $value, int $scale): Number
    {
        $factor = self::factor($scale);

        return $value->mul($factor)->floor()->div($factor, $scale);
    }

    /** The value rounded and written with exactly `$scale` decimals: 0.000 for a dinar, never 0 or 0.00. */
    public static function format(Number $value, int $scale): string
    {
        $rounded = self::round($value, $scale);
        if (0 === $rounded->compare(0)) {
            $rounded = self::zero();
        }

        return (string) $rounded->add(0, $scale);
    }

    public static function absolute(Number $value): Number
    {
        return $value->compare(0) < 0 ? $value->mul(-1) : $value;
    }

    /** @param list<Number> $values */
    public static function sum(array $values): Number
    {
        return array_reduce($values, static fn (Number $total, Number $value) => $total->add($value), self::zero());
    }

    /**
     * Splits a rounded total into shares that add up to it exactly: floor each exact share to the scale, then hand
     * the shortfall out one smallest unit at a time to the largest floored-away remainders, ties to the earliest.
     * Flooring first is what keeps the shares from ever exceeding the total. A total given rather than rounded, such
     * as what is left of a tax, can lie below the floors or more than a unit a share above them: every share then moves
     * by the same whole units first, and the rest goes by remainder as before.
     *
     * A negative total is split as the negative of its positive mirror, so a credit note's shares are its invoice's,
     * signed: flooring a negative share would push it away from zero and hand the shortfall to another line, moving a
     * unit of discount or tax between rates and leaving the credit note one unit off its invoice.
     *
     * @param list<Number> $exact the unrounded shares, in document order
     *
     * @return list<Number>
     */
    public static function allocate(Number $total, array $exact, int $scale): array
    {
        if ($total->compare(0) < 0) {
            return array_map(
                static fn (Number $share): Number => self::zero()->sub($share),
                self::allocate(self::zero()->sub($total), array_map(static fn (Number $share): Number => self::zero()->sub($share), $exact), $scale),
            );
        }
        if ([] === $exact) {
            return [];
        }
        $unit = (new Number(1))->div(self::factor($scale), $scale);
        $floors = array_map(static fn (Number $share): Number => self::floor($share, $scale), $exact);
        $remainders = array_map(static fn (Number $share, Number $floor): Number => $share->sub($floor), $exact, $floors);
        $units = (int) (string) $total->sub(self::sum($floors))->div($unit, 0);
        $count = \count($exact);
        $each = intdiv($units, $count) - ($units % $count < 0 ? 1 : 0);
        $rest = $units - $each * $count;

        $order = array_keys($exact);
        usort($order, static fn (int $a, int $b): int => $remainders[$b]->compare($remainders[$a]) ?: $a <=> $b);
        $topped = array_flip(\array_slice($order, 0, $rest));
        $moved = $unit->mul($each);

        return array_map(
            static fn (Number $floor, int $i): Number => $floor->add($moved)->add(isset($topped[$i]) ? $unit : 0),
            $floors,
            array_keys($floors),
        );
    }

    private static function factor(int $scale): Number
    {
        return (new Number(10))->pow($scale);
    }
}
