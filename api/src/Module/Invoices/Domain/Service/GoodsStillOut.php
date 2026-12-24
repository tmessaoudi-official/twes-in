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
    /** @var array<string, Uuid> the first line of the earlier invoice selling it, by product and unit */
    private array $lines = [];

    /** @param array<string, Number> $quantities by `key()` */
    private function __construct(private array $quantities)
    {
    }

    /** @param array<string, Number> $quantities by `key()` */
    public static function since(Invoice $earlier, array $quantities): self
    {
        $out = new self($quantities);
        foreach ($earlier->getLines() as $line) {
            $product = $line->getProduct();
            if (null !== $product) {
                $out->lines[self::key($product, $line->getUnit())] ??= $line->getId();
            }
        }

        return $out;
    }

    /**
     * The same, of a draft given up before it billed them: each names the line the draft said its goods left with.
     *
     * @param array<string, Number> $quantities by `key()`
     */
    public static function before(Invoice $givenUp, array $quantities): self
    {
        $out = new self($quantities);
        foreach ($givenUp->getLines() as $line) {
            $product = $line->getProduct();
            $leftWith = $line->getLeftWithLineId();
            if (null !== $product && null !== $leftWith) {
                $out->lines[self::key($product, $line->getUnit())] ??= $leftWith;
            }
        }

        return $out;
    }

    public static function none(): self
    {
        return new self([]);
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
