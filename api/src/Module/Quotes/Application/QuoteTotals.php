<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Rounding\VatRoundingPoints;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\DocumentCalculator;
use App\Fiscal\Domain\Calculation\DocumentInput;
use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\InvalidDocument;
use App\Fiscal\Domain\Calculation\LineInput;
use App\Fiscal\Domain\Calculation\Rate;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxInput;
use App\Fiscal\Domain\Calculation\UnsupportedTaxCombination;
use App\Module\Quotes\Domain\Exception\InvalidQuote;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\Model\QuoteLineTax;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Tenancy\Domain\Model\Company;

/**
 * What a quote comes to, worked out by the calculator every document shares, the way the invoice it becomes will:
 * prices as they were typed, net or tax included, each line's discount, the document discount spread over the lines, the line taxes at the rates the
 * quote keeps, rounded where the company's fiscal preset rounds VAT and at its currency's scale. A quote carries no
 * document tax: the stamp and the withholding belong to the invoice that is issued (docs/SPEC.md § 7, 2026-10-07 10:21).
 */
final readonly class QuoteTotals
{
    public function __construct(private VatRoundingPoints $points, private CurrencyScales $scales)
    {
    }

    /**
     * The totals, or what refuses them named: a line's discount amount finer than the currency or above the line on
     * `lines[i].discountAmount`, a document discount finer than the currency or above the lines' net on
     * `discountAmount`, anything else the calculator refuses on `lines`.
     *
     * @throws InvalidQuote
     */
    public function checked(Quote $quote): DocumentTotals
    {
        $this->checkLineDiscounts($quote);
        $discount = $quote->getHeader()->discountAmount;
        if (null !== $discount) {
            $scale = $this->scales->of($quote->getCompany()->getCurrency());
            if (0 !== Decimal::round(Decimal::of($discount), $scale)->compare(Decimal::of($discount))) {
                throw new InvalidQuote('discountAmount', \sprintf('The currency %s has %d decimals.', $quote->getCompany()->getCurrency(), $scale), 'invalid_discount', ['decimals' => $scale]);
            }
        }

        try {
            if (null !== $discount) {
                // In the prices' terms: a discount on prices typed tax included is held to them, not to their net.
                $undiscounted = $this->calculate($quote, null);
                $lines = Decimal::of($undiscounted->subtotalGross ?? $undiscounted->subtotalNet);
                if (Decimal::of($discount)->compare($lines) > 0) {
                    throw new InvalidQuote('discountAmount', \sprintf('A document discount is at most what the lines come to, %s.', Decimal::format($lines, 3)), 'discount_above_total');
                }
            }

            return $this->of($quote);
        } catch (InvalidDocument|UnsupportedTaxCombination $refused) {
            throw new InvalidQuote($refused->field('quantity'), $refused->getMessage(), $refused->reason);
        }
    }

    /** @throws InvalidQuote */
    private function checkLineDiscounts(Quote $quote): void
    {
        $scale = $this->scales->of($quote->getCompany()->getCurrency());
        foreach ($quote->getLines() as $i => $line) {
            $discount = $line->getDiscountAmount();
            if (null === $discount) {
                continue;
            }
            $field = \sprintf('lines[%d].discountAmount', $i);
            if (0 !== Decimal::round(Decimal::of($discount), $scale)->compare(Decimal::of($discount))) {
                throw new InvalidQuote($field, \sprintf('The currency %s has %d decimals.', $quote->getCompany()->getCurrency(), $scale), 'invalid_discount', ['decimals' => $scale]);
            }
            $amount = Decimal::round(Decimal::of($line->getQuantity())->mul(Decimal::of($line->getUnitPriceNet()), Decimal::WORKING_SCALE), $scale);
            if (Decimal::of($discount)->compare($amount) > 0) {
                throw new InvalidQuote($field, \sprintf('A line\'s discount is at most what the line comes to, %s.', Decimal::format($amount, $scale)), 'line_discount_above_total');
            }
        }
    }

    /**
     * @throws InvalidDocument           when the quote cannot be totalled
     * @throws UnsupportedTaxCombination when the lines combine taxes the calculator does not
     */
    public function of(Quote $quote): DocumentTotals
    {
        return $this->calculate($quote, $quote->getHeader()->discountAmount);
    }

    private function calculate(Quote $quote, ?string $documentDiscount): DocumentTotals
    {
        $company = $quote->getCompany();
        $lines = \array_map(static fn (QuoteLine $line): LineInput => new LineInput(
            $line->getQuantity(),
            $line->getUnitPriceNet(),
            $line->getDiscountRate(),
            \array_map(static fn (QuoteLineTax $tax): TaxInput => TaxInput::percentage($tax->getCode(), Rate::fromPercentage($tax->getRate()), $tax->entersVatBase()), $line->getTaxes()),
            discountAmount: $line->getDiscountAmount(),
        ), $quote->getLines());

        return new DocumentCalculator()->calculate(new DocumentInput(
            $this->scales->of($company->getCurrency()),
            false,
            $quote->getTaxBasis(),
            $this->points->ofDocument($company, $quote->getVatRoundingPoint(), QuoteStatus::Draft === $quote->getStatus()),
            $lines,
            $documentDiscount,
        ));
    }

    /** Reads once what each of a company's drafts on a page will ask, so a page costs the same whatever its rows. */
    public function prepare(Company $company): void
    {
        $this->points->ofCompany($company);
    }

    /** Where the quote's VAT is rounded: where it was when sent or given up, else, for a draft, the company's choice today. */
    public function pointOf(Quote $quote): RoundingPoint
    {
        return $this->points->ofDocument($quote->getCompany(), $quote->getVatRoundingPoint(), QuoteStatus::Draft === $quote->getStatus());
    }
}
