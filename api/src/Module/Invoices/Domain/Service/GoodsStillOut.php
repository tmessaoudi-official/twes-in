<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\Service;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Products\Domain\Model\Product;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * The goods an invoice credited since took out of stock, which never came back and no other invoice bills: what a new
 * invoice of the same sale finds already out. Each line drafted takes its share, so two lines never count the same
 * piece, and names the line its goods left with.
 */
final class GoodsStillOut
{
    /**
     * @param array<string, Number> $quantities by `key()`
     * @param array<string, Uuid>   $lines      the line each left with, by `key()`
     */
    private function __construct(private array $quantities, private readonly array $lines)
    {
    }

    /**
     * What left with one earlier invoice names its line; the earlier one may have sold less than those before it, whose
     * own lines the rest names.
     *
     * @param array<string, Number> $quantities by `key()`
     * @param array<string, Uuid>   $leftWith   a line of the invoices sharing its goods each is still out with, by `key()`
     */
    public static function since(Invoice $earlier, array $quantities, array $leftWith): self
    {
        $lines = [];
        foreach ($earlier->getLines() as $line) {
            $product = $line->getProduct();
            if (null !== $product) {
                $lines[self::key($product, $line->getUnit())] ??= $line->getId();
            }
        }

        return new self($quantities, $lines + $leftWith);
    }

    /**
     * The same, of a draft given up before it billed them: each names the line the draft said its goods left with.
     *
     * @param array<string, Number> $quantities by `key()`
     * @param array<string, Uuid>   $leftWith   a line of the invoices before it each is still out with, by `key()`
     */
    public static function before(Invoice $givenUp, array $quantities, array $leftWith): self
    {
        $lines = [];
        foreach ($givenUp->getLines() as $line) {
            $product = $line->getProduct();
            $named = $line->getLeftWithLineId();
            if (null !== $product && null !== $named) {
                $lines[self::key($product, $line->getUnit())] ??= $named;
            }
        }

        return new self($quantities, $lines + $leftWith);
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /** One product, merged away since or not, counted in one unit: no unit converts into another. */
    public static function key(Product $product, Unit $unit): string
    {
        return $product->standingFor()->getId()->toRfc4122().' '.$unit->getId()->toRfc4122();
    }

    /** The line the goods of a new line left with, its quantity taken off what is still out; null when none of them is. */
    public function take(?Product $product, Unit $unit, string $quantity): ?Uuid
    {
        if (null === $product) {
            return null;
        }
        $key = self::key($product, $unit);
        $left = $this->quantities[$key] ?? Decimal::zero();
        if ($left->compare(0) <= 0 || !isset($this->lines[$key])) {
            return null;
        }
        $this->quantities[$key] = $left->sub(Decimal::of($quantity));

        return $this->lines[$key];
    }
}
