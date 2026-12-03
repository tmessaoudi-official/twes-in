<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Domain\ValueObject;

use App\Fiscal\Domain\Calculation\Decimal;

/**
 * A price kept while the cost under it moved: the cost the price was set against, the cost now and the price, from which
 * the old margin, the new one and the price that keeps the old one follow.
 */
final readonly class PriceReview
{
    public function __construct(
        public string $previousCost,
        public string $cost,
        public string $price,
    ) {
    }

    /**
     * The price that keeps the margin the product had: its rate, the price scaled by the cost's move, worked out in full
     * and rounded once, so a margin read off a rounded rate never drifts it; or its amount, the price moved by what the
     * cost moved. A price never goes below nothing: where keeping the amount would take it there, the rate is kept.
     */
    public function suggestedPrice(int $scale, MarginKept $kept = MarginKept::Rate): string
    {
        if (MarginKept::Amount === $kept) {
            $moved = Decimal::of($this->price)->add(Decimal::of($this->cost))->sub(Decimal::of($this->previousCost));
            if ($moved->compare(Decimal::zero()) >= 0) {
                return Decimal::format($moved, $scale);
            }
        }
        $scaled = Decimal::of($this->price)
            ->mul(Decimal::of($this->cost), Decimal::WORKING_SCALE)
            ->div(Decimal::of($this->previousCost), Decimal::WORKING_SCALE);

        return Decimal::format($scaled, $scale);
    }

    /** The margin the price left over the cost it was set against, as a percentage of the price, to one decimal. */
    public function previousMargin(): string
    {
        return Margin::percentOf($this->price, $this->previousCost);
    }

    /** The margin the same price leaves over the cost now. */
    public function margin(): string
    {
        return Margin::percentOf($this->price, $this->cost);
    }

    /** The margin before, as a percentage of the cost it was set against: null for a cost of nothing. */
    public function previousMarkup(): ?string
    {
        return Margin::markupOf($this->price, $this->previousCost);
    }

    /** The margin now, as a percentage of the cost now. */
    public function markup(): ?string
    {
        return Margin::markupOf($this->price, $this->cost);
    }
}
