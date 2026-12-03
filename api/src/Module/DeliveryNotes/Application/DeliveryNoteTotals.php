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
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Tenancy\Domain\Model\Company;

/**
 * What a delivery note's lines come to, worked out by the calculator every document shares: prices net of tax, the
 * line taxes at the rates the note keeps, rounded where the company's fiscal preset rounds VAT and at its currency's
 * scale. A delivery note carries no discount and no document tax.
 */
final readonly class DeliveryNoteTotals
{
    public function __construct(private VatRoundingPoints $points, private CurrencyScales $scales)
    {
    }

    /**
     * The totals, or the calculator's refusal named on the note's `lines`.
     *
     * @throws InvalidDeliveryNote
     */
    public function checked(DeliveryNote $note): DocumentTotals
    {
        try {
            return $this->of($note);
        } catch (InvalidDocument|UnsupportedTaxCombination $refused) {
            throw new InvalidDeliveryNote($refused->field('quantity'), $refused->getMessage(), $refused->reason);
        }
    }

    /**
     * @param array<string, string> $taken quantities already taken from lines, by line id: what is left of each is totalled
     *
     * @throws InvalidDocument           when the lines cannot be totalled
     * @throws UnsupportedTaxCombination when the lines combine taxes the calculator does not
     */
    public function of(DeliveryNote $note, array $taken = []): DocumentTotals
    {
        $company = $note->getCompany();
        $lines = array_map(static fn (DeliveryNoteLine $line): LineInput => new LineInput(
            self::left($line, $taken),
            $line->getUnitPriceNet(),
            null,
            array_map(static fn (DeliveryNoteLineTax $tax): TaxInput => TaxInput::percentage($tax->getCode(), Rate::fromPercentage($tax->getRate()), $tax->entersVatBase()), $line->getTaxes()),
        ), $note->getLines());

        return new DocumentCalculator()->calculate(new DocumentInput(
            $this->scales->of($company->getCurrency()),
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

    /** Where the note's VAT is rounded: where it was when validated, else, for a draft, the company's choice today. */
    /** Reads once what each of a company's drafts on a page will ask, so a page costs the same whatever its rows. */
    public function prepare(Company $company): void
    {
        $this->points->ofCompany($company);
    }

    public function pointOf(DeliveryNote $note): RoundingPoint
    {
        return $this->points->ofDocument($note->getCompany(), $note->getVatRoundingPoint(), DeliveryNoteStatus::Draft === $note->getStatus());
    }
}
