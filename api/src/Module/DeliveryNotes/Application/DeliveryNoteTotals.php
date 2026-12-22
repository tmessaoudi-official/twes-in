<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application;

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
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Calculation\TaxInput;
use App\Fiscal\Domain\Calculation\UnsupportedTaxCombination;
use App\Module\DeliveryNotes\Application\Quotes\DiscountShare;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Tenancy\Domain\Model\Company;

/**
 * What a delivery note's lines come to, worked out by the calculator every document shares: prices net of tax, the
 * line taxes at the rates the note keeps, rounded where the company's fiscal preset rounds VAT and at its currency's
 * scale. A note carries no document tax and no discount of its own: one delivering a discounted quote line is totalled with
 * the discount `Quotes/NoteDiscounts` gives that line, which saving never checks, since the quote's was checked already.
 */
final readonly class DeliveryNoteTotals
{
    public function __construct(private VatRoundingPoints $points, private CurrencyScales $scales)
    {
    }

    /**
     * The totals, or the calculator's refusal named on the note's `lines`.
     *
     * @param array<string, array{?string, ?string}> $discounts as `of` takes them
     *
     * @throws InvalidDeliveryNote
     */
    public function checked(DeliveryNote $note, array $discounts = []): DocumentTotals
    {
        try {
            return $this->of($note, [], $discounts);
        } catch (InvalidDocument|UnsupportedTaxCombination $refused) {
            throw new InvalidDeliveryNote($refused->field('quantity'), $refused->getMessage(), $refused->reason);
        }
    }

    /**
     * @param array<string, string>                  $taken     quantities already taken from lines, by line id: what is left of
     *                                                          each is totalled
     * @param array<string, array{?string, ?string}> $discounts a discount rate or a line's whole amount, by line id; an
     *                                                          amount is taken in proportion to what is left of the line
     *
     * @throws InvalidDocument           when the lines cannot be totalled
     * @throws UnsupportedTaxCombination when the lines combine taxes the calculator does not
     */
    public function of(DeliveryNote $note, array $taken = [], array $discounts = []): DocumentTotals
    {
        $company = $note->getCompany();
        $scale = $this->scales->of($company->getCurrency());
        $lines = array_map(static function (DeliveryNoteLine $line) use ($taken, $discounts, $scale): LineInput {
            $left = self::left($line, $taken);
            [$rate, $amount] = $discounts[$line->getId()->toRfc4122()] ?? [null, null];
            if (null !== $amount && 0 !== Decimal::of($left)->compare(Decimal::of($line->getQuantity()))) {
                $amount = Decimal::format(DiscountShare::of(Decimal::of($amount), Decimal::of($line->getQuantity()), Decimal::zero(), Decimal::zero(), $left, $line->getUnitPriceNet(), $scale), 3);
            }

            return new LineInput(
                $left,
                $line->getUnitPriceNet(),
                $rate,
                array_map(static fn (DeliveryNoteLineTax $tax): TaxInput => TaxInput::percentage($tax->getCode(), Rate::fromPercentage($tax->getRate()), $tax->entersVatBase()), $line->getTaxes()),
                discountAmount: $amount,
            );
        }, $note->getLines());

        return new DocumentCalculator()->calculate(new DocumentInput(
            $scale,
            false,
            TaxBasis::Exclusive,
            $this->pointOf($note),
            $lines,
        ));
    }

    /** @param array<string, string> $taken */
    private static function left(DeliveryNoteLine $line, array $taken): string
    {
        $left = Decimal::of($line->getQuantity())->sub(Decimal::of($taken[$line->getId()->toRfc4122()] ?? '0'));

        return Decimal::format($left->compare(0) > 0 ? $left : Decimal::zero(), 3);
    }

    /** Reads once what each of a company's drafts on a page will ask, so a page costs the same whatever its rows. */
    public function prepare(Company $company): void
    {
        $this->points->ofCompany($company);
    }

    /** Where the note's VAT is rounded: where it was when validated, else, for a draft, the company's choice today. */
    public function pointOf(DeliveryNote $note): RoundingPoint
    {
        return $this->points->ofDocument($note->getCompany(), $note->getVatRoundingPoint(), DeliveryNoteStatus::Draft === $note->getStatus());
    }
}
