<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Fiscal\Application\Corrections\StampOnCorrections;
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
use App\Fiscal\Domain\ValueObject\ChargeLeftOut;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Model\InvoiceLineTax;
use App\Module\Invoices\Domain\Model\InvoiceTax;
use App\Module\Invoices\Domain\ValueObject\InvoiceFigures;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * What an invoice or a credit note comes to, worked out by the calculator every document shares: prices net of tax,
 * each line's discount, the document discount spread over the lines, the line taxes at the rates the document keeps,
 * then its fixed charges and its withholdings, rounded where the company's fiscal preset rounds VAT and at its
 * currency's scale. A credit note's figures are negative, and it gives back its share of its invoice's discounts and
 * withholdings, and its stamp as the preset says.
 */
final readonly class InvoiceTotals
{
    public function __construct(private CurrencyScales $scales, private VatRoundingPoints $points, private StampOnCorrections $stamps)
    {
    }

    /** The decimals of the document's currency. */
    public function scaleOf(Invoice $invoice): int
    {
        return $this->scales->of($invoice->getCompany()->getCurrency());
    }

    /**
     * The totals, or what refuses them named: a line's discount amount finer than the currency or above the line on
     * `lines[i].discountAmount`, a document discount finer than the currency or above the lines' net on
     * `discountAmount`, deposits given back above what the invoice comes to on the first line giving one back
     * (`lines[i].deductsInvoiceId`), anything else the calculator refuses on `lines`.
     *
     * @throws InvalidInvoice
     */
    public function checked(Invoice $invoice): DocumentTotals
    {
        $corrected = InvoiceType::CreditNote === $invoice->getType() ? $invoice->getCorrectedInvoice() : null;
        if (null !== $corrected && TaxBasis::Inclusive === $invoice->getTaxBasis() && !self::givesBackWhole($corrected, $invoice)) {
            throw new InvalidInvoice('lines', 'An invoice typed tax included is credited whole: each of its lines, at its quantity, price, discount and taxes.', 'credit_note_taxes_included_whole');
        }
        $this->checkLineDiscounts($invoice);
        $discount = $invoice->getHeader()->discountAmount;
        if (null !== $discount) {
            $scale = $this->scales->of($invoice->getCompany()->getCurrency());
            if (0 !== Decimal::round(Decimal::of($discount), $scale)->compare(Decimal::of($discount))) {
                throw new InvalidInvoice('discountAmount', \sprintf('The currency %s has %d decimals.', $invoice->getCompany()->getCurrency(), $scale), 'invalid_discount', ['decimals' => $scale]);
            }
        }

        try {
            if (null !== $discount) {
                // In the prices' terms: a discount on prices typed tax included is held to them, not to their net.
                $undiscounted = $this->calculate($invoice, null);
                $lines = Decimal::absolute(Decimal::of($undiscounted->subtotalGross ?? $undiscounted->subtotalNet));
                if (Decimal::of($discount)->compare($lines) > 0) {
                    throw new InvalidInvoice('discountAmount', \sprintf('A document discount is at most what the lines come to, %s.', Decimal::format($lines, 3)), 'discount_above_total');
                }
            }

            $totals = $this->of($invoice);
        } catch (InvalidDocument|UnsupportedTaxCombination $refused) {
            if ('deposits_beyond_invoice' === $refused->reason) {
                throw self::beyondItsDeposits($invoice);
            }
            throw new InvalidInvoice($refused->field('quantity'), $refused->getMessage(), $refused->reason);
        }
        // The calculator holds the net above zero; the deposits' taxes are theirs, so they may still take more off than
        // what is sold owes. A draft already saved so is still read, which is why the calculator does not refuse it.
        if (InvoiceType::Invoice === $invoice->getType() && Decimal::of($totals->amountDue)->compare(0) < 0) {
            throw self::beyondItsDeposits($invoice);
        }

        return $totals;
    }

    /** The refusal of an invoice coming to less than the deposits it gives back, on the first line giving one back. */
    private static function beyondItsDeposits(Invoice $invoice): InvalidInvoice
    {
        $first = null;
        $references = [];
        foreach ($invoice->getLines() as $index => $line) {
            $deposit = $line->getDeduction()?->deposit;
            if (null !== $deposit) {
                $first ??= $index;
                $references[$deposit->getId()->toRfc4122()] = $deposit->getNumber() ?? throw new \LogicException('A deposit given back is issued, and numbered.');
            }
        }
        $references = implode(', ', $references);

        return new InvalidInvoice(\sprintf('lines[%d].deductsInvoiceId', $first ?? throw new \LogicException('Only deposits given back bring an invoice below zero.')), \sprintf('An invoice never comes to less than the deposits it gives back, taxes included: %s.', $references), 'deposits_beyond_invoice', ['references' => $references]);
    }

    /** @throws InvalidInvoice */
    private function checkLineDiscounts(Invoice $invoice): void
    {
        $scale = $this->scales->of($invoice->getCompany()->getCurrency());
        foreach ($invoice->getLines() as $i => $line) {
            $discount = $line->getDiscountAmount();
            if (null === $discount) {
                continue;
            }
            $field = \sprintf('lines[%d].discountAmount', $i);
            if (0 !== Decimal::round(Decimal::of($discount), $scale)->compare(Decimal::of($discount))) {
                throw new InvalidInvoice($field, \sprintf('The currency %s has %d decimals.', $invoice->getCompany()->getCurrency(), $scale), 'invalid_discount', ['decimals' => $scale]);
            }
            $amount = Decimal::round(Decimal::of($line->getQuantity())->mul(Decimal::of($line->getUnitPriceNet()), Decimal::WORKING_SCALE), $scale);
            if (Decimal::of($discount)->compare($amount) > 0) {
                throw new InvalidInvoice($field, \sprintf('A line\'s discount is at most what the line comes to, %s.', Decimal::format($amount, $scale)), 'line_discount_above_total');
            }
        }
    }

    /**
     * What a document prints: a draft's figures worked out now, an issued document's as issuing wrote them and a draft
     * given up's as cancelling kept them, never recomputed (docs/SPEC.md § 7, 2026-09-14). Amounts at the currency's scale.
     *
     * @throws InvalidDocument           when a draft cannot be totalled
     * @throws UnsupportedTaxCombination when a draft's lines combine taxes the calculator does not
     */
    public function figures(Invoice $invoice): InvoiceFigures
    {
        $scale = $this->scales->of($invoice->getCompany()->getCurrency());

        return ($invoice->getIssuedFigures() ?? $invoice->getGivenUpFigures())?->atScale($scale) ?? InvoiceFigures::of($this->of($invoice), $scale);
    }

    /**
     * What a document still charges net of tax: what it comes to less what its issued credit notes took back, nothing
     * once it is cancelled. What a deposit takes of its quote is this, wherever a quote's deposits are added up.
     *
     * @throws InvalidDocument           when a draft cannot be totalled
     * @throws UnsupportedTaxCombination when a draft's lines combine taxes the calculator does not
     */
    public function netStillCharged(Invoice $invoice): Number
    {
        return InvoiceStatus::Cancelled === $invoice->getStatus() ? Decimal::zero() : Decimal::of($this->figures($invoice)->totalNet)->sub(Decimal::of($invoice->netCredited()));
    }

    /**
     * The figures issuing fixes, checked as a draft's are.
     *
     * @throws InvalidInvoice
     */
    public function issued(Invoice $invoice): InvoiceFigures
    {
        return InvoiceFigures::of($this->checked($invoice), $this->scales->of($invoice->getCompany()->getCurrency()));
    }

    /**
     * @throws InvalidDocument           when the document cannot be totalled
     * @throws UnsupportedTaxCombination when the lines combine taxes the calculator does not
     */
    public function of(Invoice $invoice): DocumentTotals
    {
        $corrected = InvoiceType::CreditNote === $invoice->getType() ? $invoice->getCorrectedInvoice() : null;
        if (null === $corrected) {
            return $this->calculate($invoice, $invoice->getHeader()->discountAmount);
        }
        if (TaxBasis::Inclusive === $invoice->getTaxBasis()) {
            // Its net is worked out of the prices typed, so what is left of one is no figure to complete: given back whole,
            // it is the invoice worked out again; in part, a draft still read, which `checked` refuses.
            $whole = self::givesBackWhole($corrected, $invoice);

            return $this->calculate($invoice, $whole ? $corrected->getHeader()->discountAmount : null, $whole);
        }
        // What a credit note gives back of its invoice's discount and stamp follows from what its lines come to.
        $siblings = self::issuedSiblings($corrected, $invoice);
        $base = $this->calculate($invoice, null)->subtotalNet;
        $completes = self::completes($corrected, $siblings, $base);
        $discount = $this->documentDiscountGivenBack($corrected, $siblings, $base, $completes);
        $totals = $this->calculate($invoice, $discount, $completes);
        $left = $completes ? $this->taxesLeft($invoice, $corrected, $siblings, $totals) : [];

        return [] === $left ? $totals : $this->calculate($invoice, $discount, $completes, $left);
    }

    /**
     * Whether a credit note is its whole invoice, line for line: nothing credited of it yet, and each line once at its
     * own quantity, price, discount and taxes.
     */
    private static function givesBackWhole(Invoice $corrected, Invoice $correction): bool
    {
        $credited = [];
        foreach ($corrected->getLines() as $line) {
            $credited[$line->getId()->toRfc4122()] = $line;
        }
        $codes = static fn (InvoiceLine $line): array => \array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $line->getTaxes());
        foreach ($correction->getLines() as $line) {
            $id = $line->getCreditedLineId()?->toRfc4122() ?? '';
            $whole = $credited[$id] ?? null;
            if (null === $whole || 0 !== Decimal::of($line->getQuantity())->compare(Decimal::of($whole->getQuantity())) || !self::sameTerms($line, $whole)
                || 0 !== Decimal::of($line->getDiscountAmount() ?? '0')->compare(Decimal::of($whole->getDiscountAmount() ?? '0')) || $codes($line) !== $codes($whole)) {
                return false;
            }
            unset($credited[$id]);
        }

        return [] === $credited && [] === self::issuedSiblings($corrected, $correction);
    }

    /**
     * What is left of each percentage tax its invoice charged, for the credit note completing it: the invoice rounded
     * each tax once over its lines and each credit note rounds its own, so taken alone the credit notes can come to a
     * unit more or less than the invoice charged. Only where the difference is what that rounding can make, one unit a
     * credit note at most, or one a line carrying the tax where each line rounds its own, so a note crediting other
     * figures is never bent to the invoice's.
     *
     * @param list<Invoice> $siblings
     *
     * @return array<string, string>
     */
    private function taxesLeft(Invoice $correction, Invoice $corrected, array $siblings, DocumentTotals $totals): array
    {
        $scale = $this->scales->of($corrected->getCompany()->getCurrency());
        $left = [];
        foreach ($corrected->getIssuedFigures()->taxes ?? [] as $tax) {
            $left[$tax['code']] = ($left[$tax['code']] ?? Decimal::zero())->add(Decimal::absolute(Decimal::of($tax['amount'])));
        }
        foreach ($siblings as $sibling) {
            foreach ($sibling->getIssuedFigures()->taxes ?? [] as $tax) {
                if (isset($left[$tax['code']])) {
                    $left[$tax['code']] = $left[$tax['code']]->sub(Decimal::absolute(Decimal::of($tax['amount'])));
                }
            }
        }
        $given = [];
        foreach ($totals->taxes as $tax) {
            $amount = $left[$tax->code] ?? null;
            $gap = null === $amount ? null : Decimal::absolute(Decimal::absolute(Decimal::of($tax->amount))->sub($amount));
            if (null !== $gap && 0 !== $gap->compare(0) && $gap->compare(self::units($this->roundings([$correction, ...$siblings], $tax->code), $scale)) <= 0 && $amount->compare(0) >= 0) {
                $given[$tax->code] = Decimal::format($amount, $scale);
            }
        }

        return $given;
    }

    /**
     * How many times these credit notes rounded a tax: once each, or once a line carrying it.
     *
     * @param list<Invoice> $creditNotes
     */
    private function roundings(array $creditNotes, string $code): int
    {
        $times = 0;
        foreach ($creditNotes as $creditNote) {
            $times += RoundingPoint::PerLine !== $this->pointOf($creditNote) ? 1 : \count(array_filter(
                $creditNote->getLines(),
                static fn (InvoiceLine $line): bool => array_any($line->getTaxes(), static fn (InvoiceLineTax $tax): bool => $tax->getCode() === $code),
            ));
        }

        return $times;
    }

    /** That many of the currency's smallest unit. */
    private static function units(int $count, int $scale): Number
    {
        return Decimal::of((string) $count)->div((new Number(10))->pow($scale), $scale);
    }

    /**
     * What each line of a credit note comes to where it completes the invoice line it names, piece after piece: the
     * invoice rounded that line once and each credit note rounds its pieces, so they can come to a unit more or less
     * than the line. It takes what is left of the line's net where the difference is what that rounding can make, one
     * unit each time the line was rounded, and only while every piece was credited at the line's own price and rate: a
     * price someone changed, on this note or on one before it, is theirs, never a rounding.
     *
     * @return array<int, string> by the line's position
     */
    private function lineNetsLeft(Invoice $correction): array
    {
        $corrected = InvoiceType::CreditNote === $correction->getType() ? $correction->getCorrectedInvoice() : null;
        if (null === $corrected || TaxBasis::Inclusive === $correction->getTaxBasis()) {
            return [];
        }
        $figures = $corrected->getIssuedFigures()->lines ?? [];
        $credited = $priced = [];
        foreach ($corrected->getLines() as $index => $line) {
            if (null === $line->getDeduction() && isset($figures[$index])) {
                $priced[$line->getId()->toRfc4122()] = $line;
                $credited[$line->getId()->toRfc4122()] = [Decimal::of($line->getQuantity()), Decimal::absolute(Decimal::of($figures[$index]['net']))];
            }
        }
        $quantity = array_fill_keys(array_keys($credited), Decimal::zero());
        $net = $quantity;
        $times = array_fill_keys(array_keys($credited), 1);
        $take = static function (string $id, string $pieces, string $amount) use (&$quantity, &$net, &$times): void {
            $quantity[$id] = $quantity[$id]->add(Decimal::of($pieces));
            $net[$id] = $net[$id]->add(Decimal::absolute(Decimal::of($amount)));
            ++$times[$id];
        };
        $repriced = [];
        foreach (self::issuedSiblings($corrected, $correction) as $sibling) {
            foreach ($sibling->getLines() as $index => $line) {
                $id = $line->getCreditedLineId()?->toRfc4122() ?? '';
                if (isset($credited[$id], $priced[$id])) {
                    $repriced[$id] = ($repriced[$id] ?? false) || !self::sameTerms($line, $priced[$id]);
                    $take($id, $line->getQuantity(), $sibling->getIssuedFigures()->lines[$index]['net'] ?? '0');
                }
            }
        }

        $scale = $this->scales->of($corrected->getCompany()->getCurrency());
        $own = null;
        $left = [];
        foreach ($correction->getLines() as $position => $line) {
            $id = $line->getCreditedLineId()?->toRfc4122() ?? '';
            if (!isset($credited[$id], $priced[$id])) {
                continue;
            }
            $repriced[$id] = ($repriced[$id] ?? false) || !self::sameTerms($line, $priced[$id]);
            $own ??= $this->calculated($correction, null, false, [], [])->lines;
            $before = $net[$id];
            $take($id, $line->getQuantity(), $own[$position]->net);
            if ($repriced[$id] || 0 !== $quantity[$id]->compare($credited[$id][0])) {
                continue;
            }
            $rest = $credited[$id][1]->sub($before);
            $gap = Decimal::absolute($rest->sub(Decimal::absolute(Decimal::of($own[$position]->net))));
            if (0 !== $gap->compare(0) && $gap->compare(self::units($times[$id], $scale)) <= 0 && $rest->compare(0) >= 0) {
                $left[$position] = Decimal::format($rest, $scale);
            }
        }

        return $left;
    }

    /** Whether a piece is credited at the invoice line's own price and discount rate; a discount given as an amount is shared by quantity. */
    private static function sameTerms(InvoiceLine $piece, InvoiceLine $line): bool
    {
        return 0 === Decimal::of($piece->getUnitPriceNet())->compare(Decimal::of($line->getUnitPriceNet()))
            && 0 === Decimal::of($piece->getDiscountRate() ?? '0')->compare(Decimal::of($line->getDiscountRate() ?? '0'));
    }

    /**
     * What each line of a credit note gives back of the discount of the invoice line it names, when that line was
     * discounted by an amount: its share by quantity, never more than what the credit notes already issued left of it,
     * and all that is left once the line is credited in full (docs/fiscal/TN.md § 4a), so the credit notes of a line
     * add up to its discount exactly. Lines naming none, or a line discounted by a rate, keep what they say.
     *
     * @param list<array{0: Uuid|null, 1: string, 2: string}> $lines each line's credited line, quantity and unit price
     *
     * @return array<int, string> by the line's position
     */
    public function lineDiscountsGivenBack(Invoice $correction, array $lines): array
    {
        $corrected = $correction->getCorrectedInvoice();
        if (InvoiceType::CreditNote !== $correction->getType() || null === $corrected) {
            return [];
        }
        $scale = $this->scales->of($corrected->getCompany()->getCurrency());
        $credited = [];
        foreach ($corrected->getLines() as $line) {
            $credited[$line->getId()->toRfc4122()] = $line;
        }
        // What the credit notes already issued took of each line, then what this one takes, line after line.
        $taken = [];
        foreach (self::issuedSiblings($corrected, $correction) as $sibling) {
            foreach ($sibling->getLines() as $line) {
                $id = $line->getCreditedLineId()?->toRfc4122();
                if (null !== $id) {
                    $taken[$id] = [
                        ($taken[$id][0] ?? Decimal::zero())->add(Decimal::of($line->getQuantity())),
                        ($taken[$id][1] ?? Decimal::zero())->add(Decimal::of($line->getDiscountAmount() ?? '0')),
                    ];
                }
            }
        }

        $amounts = [];
        foreach ($lines as $position => [$creditedLineId, $quantity, $unitPrice]) {
            $line = $credited[$creditedLineId?->toRfc4122() ?? ''] ?? null;
            $discount = $line?->getDiscountAmount();
            if (null === $line || null === $discount) {
                continue;
            }
            $id = $line->getId()->toRfc4122();
            [$quantityTaken, $discountTaken] = $taken[$id] ?? [Decimal::zero(), Decimal::zero()];
            $left = Decimal::of($discount)->sub($discountTaken);
            $left = $left->compare(0) > 0 ? $left : Decimal::zero();
            $whole = Decimal::of($line->getQuantity());
            $share = $quantityTaken->add(Decimal::of($quantity))->compare($whole) >= 0
                ? $left
                : self::least(Decimal::round(Decimal::of($discount)->mul(Decimal::of($quantity), Decimal::WORKING_SCALE)->div($whole, Decimal::WORKING_SCALE), $scale), $left);
            $share = self::least($share, Decimal::round(Decimal::of($quantity)->mul(Decimal::of($unitPrice), Decimal::WORKING_SCALE), $scale));
            $amounts[$position] = Decimal::format($share, 3);
            $taken[$id] = [$quantityTaken->add(Decimal::of($quantity)), $discountTaken->add($share)];
        }

        return $amounts;
    }

    /**
     * Writes on a draft credit note what its lines give back of their invoice lines' discounts, as they stand now: a
     * credit note issued since it was last saved may have taken some of them.
     */
    public function settleLineDiscounts(Invoice $correction): void
    {
        $lines = $correction->getLines();
        $amounts = $this->lineDiscountsGivenBack($correction, \array_map(static fn (InvoiceLine $line): array => [$line->getCreditedLineId(), $line->getQuantity(), $line->getUnitPriceNet()], $lines));
        if ([] === $amounts) {
            return;
        }
        $byId = [];
        foreach ($amounts as $position => $amount) {
            $byId[$lines[$position]->getId()->toRfc4122()] = $amount;
        }
        $correction->giveBackLineDiscounts($byId);
    }

    /**
     * The credit notes of an invoice already issued, but the one being worked out: a draft has taken nothing.
     *
     * @return list<Invoice>
     */
    private static function issuedSiblings(Invoice $corrected, Invoice $correction): array
    {
        return array_values(array_filter(
            $corrected->getCorrections(),
            static fn (Invoice $sibling): bool => !$sibling->getId()->equals($correction->getId()) && null !== $sibling->getIssuedFigures(),
        ));
    }

    /**
     * Whether a credit note whose lines come to `$base` completes its invoice: it credits at least what the lines of the
     * invoice came to, less what its credit notes already issued credited.
     *
     * @param list<Invoice> $siblings
     */
    private static function completes(Invoice $corrected, array $siblings, string $base): bool
    {
        $left = Decimal::absolute(Decimal::of($corrected->getIssuedFigures()->subtotalNet ?? '0'));
        foreach ($siblings as $sibling) {
            $left = $left->sub(Decimal::absolute(Decimal::of($sibling->getIssuedFigures()->subtotalNet ?? '0')));
        }

        return Decimal::absolute(Decimal::of($base))->compare($left) >= 0;
    }

    /**
     * What a credit note gives back of its invoice's document discount, spread over the lines by their base as the
     * calculator spreads it: its share by its base of what the invoice sold, never more than what the credit notes
     * already issued left, and all that is left from the credit note completing the invoice (docs/fiscal/TN.md § 4a).
     * Null when there is none.
     *
     * @param list<Invoice> $siblings
     */
    private function documentDiscountGivenBack(Invoice $corrected, array $siblings, string $base, bool $completes): ?string
    {
        $figures = $corrected->getIssuedFigures();
        $discount = Decimal::absolute(Decimal::of($figures->documentDiscount ?? '0'));
        if ($discount->compare(0) <= 0) {
            return null;
        }
        $left = $discount;
        foreach ($siblings as $sibling) {
            $left = $left->sub(Decimal::absolute(Decimal::of($sibling->getIssuedFigures()->documentDiscount ?? '0')));
        }
        $base = Decimal::absolute(Decimal::of($base));
        $invoiceBase = Decimal::absolute(self::soldBy($corrected));
        if ($left->compare(0) <= 0 || $invoiceBase->compare(0) <= 0) {
            return null;
        }
        $scale = $this->scales->of($corrected->getCompany()->getCurrency());
        $share = $completes ? $left : self::least(Decimal::round($discount->mul($base, Decimal::WORKING_SCALE)->div($invoiceBase, Decimal::WORKING_SCALE), $scale), $left);
        $share = self::least($share, $base);

        return $share->compare(0) > 0 ? Decimal::format($share, $scale) : null;
    }

    /** What an issued invoice's lines came to but those giving a deposit back, which take no share of its discount. */
    private static function soldBy(Invoice $invoice): Number
    {
        $figures = $invoice->getIssuedFigures()->lines ?? [];
        $sold = array_filter($invoice->getLines(), static fn (InvoiceLine $line): bool => null === $line->getDeduction());

        return Decimal::sum(\array_map(static fn (int $index): Number => Decimal::of($figures[$index]['net'] ?? '0'), array_keys($sold)));
    }

    private static function least(Number $one, Number $other): Number
    {
        return $one->compare($other) <= 0 ? $one : $other;
    }

    /**
     * What a credit note gives back of the stamp its invoice charged, by code: per its rule (`stampRuleOf`), once, all
     * of it from the credit note completing the invoice (docs/fiscal/TN.md § 4a), or never.
     *
     * @return array<string, string>
     */
    private function stampsGivenBack(Invoice $corrected, Invoice $correction, bool $completes): array
    {
        if (!$completes || StampOnCorrection::GivenBackOnce !== $this->stampRuleOf($correction)) {
            return [];
        }

        return self::stampsLeft($corrected, self::issuedSiblings($corrected, $correction));
    }

    /**
     * Why the figures leave out each fixed charge or withholding chosen on the document, by code: the screen says what
     * holds rather than guessing it from a charge missing. An invoice charges every fixed charge it is given, and
     * withholds from the withholding's threshold on; a credit note gives back what its invoice charged and withheld.
     *
     * @return array<string, ChargeLeftOut>
     *
     * @throws InvalidDocument           when the document cannot be totalled
     * @throws UnsupportedTaxCombination when the lines combine taxes the calculator does not
     */
    public function chargesLeftOut(Invoice $invoice): array
    {
        $corrected = InvoiceType::CreditNote === $invoice->getType() ? $invoice->getCorrectedInvoice() : null;
        if (null === $corrected) {
            $withheld = array_column($this->of($invoice)->withholdings, 'code');
            $chosen = \array_map(static fn (InvoiceTax $tax): string => $tax->getCode(), array_filter($invoice->getDocumentTaxes(), static fn (InvoiceTax $tax): bool => TaxKind::FixedDocument !== $tax->getKind()));

            return array_fill_keys(array_diff($chosen, $withheld), ChargeLeftOut::BelowThreshold);
        }
        $siblings = self::issuedSiblings($corrected, $invoice);
        $withheld = $this->remainingWithholdings($corrected, $invoice);
        $completes = TaxBasis::Inclusive === $invoice->getTaxBasis()
            ? self::givesBackWhole($corrected, $invoice)
            : self::completes($corrected, $siblings, $this->calculate($invoice, null)->subtotalNet);
        $kept = StampOnCorrection::Kept === $this->stampRuleOf($invoice);
        $left = self::stampsLeft($corrected, $siblings);
        $out = [];
        foreach ($invoice->getDocumentTaxes() as $tax) {
            $why = match (true) {
                TaxKind::FixedDocument !== $tax->getKind() => isset($withheld[$tax->getCode()]) ? null : ChargeLeftOut::NotCharged,
                $kept => ChargeLeftOut::Kept,
                !isset($left[$tax->getCode()]) => ChargeLeftOut::NotCharged,
                !$completes => ChargeLeftOut::GivenBackByCompletingNote,
                default => null,
            };
            if (null !== $why) {
                $out[$tax->getCode()] = $why;
            }
        }

        return $out;
    }

    /**
     * What is left to give back of each stamp the invoice charged, by code, once its credit notes already issued gave
     * theirs: none for a code it never charged.
     *
     * @param list<Invoice> $siblings
     *
     * @return array<string, string>
     */
    private static function stampsLeft(Invoice $corrected, array $siblings): array
    {
        $left = [];
        foreach ($corrected->getIssuedFigures()->fixedTaxes ?? [] as $charge) {
            $left[$charge['code']] = ($left[$charge['code']] ?? Decimal::zero())->add(Decimal::absolute(Decimal::of($charge['amount'])));
        }
        foreach ($siblings as $sibling) {
            foreach ($sibling->getIssuedFigures()->fixedTaxes ?? [] as $charge) {
                if (isset($left[$charge['code']])) {
                    $left[$charge['code']] = $left[$charge['code']]->sub(Decimal::absolute(Decimal::of($charge['amount'])));
                }
            }
        }

        return \array_map(static fn (Number $amount): string => Decimal::format($amount, 3), array_filter($left, static fn (Number $amount): bool => $amount->compare(0) > 0));
    }

    /** @param array<string, string> $taxesLeft */
    private function calculate(Invoice $invoice, ?string $documentDiscount, bool $completes = false, array $taxesLeft = []): DocumentTotals
    {
        return $this->calculated($invoice, $documentDiscount, $completes, $taxesLeft, $this->lineNetsLeft($invoice));
    }

    /**
     * @param array<string, string> $taxesLeft
     * @param array<int, string>    $netsLeft  by the line's position
     */
    private function calculated(Invoice $invoice, ?string $documentDiscount, bool $completes, array $taxesLeft, array $netsLeft): DocumentTotals
    {
        $company = $invoice->getCompany();
        $documentLines = $invoice->getLines();
        $lines = \array_map(static fn (InvoiceLine $line, int $position): LineInput => new LineInput(
            $line->getQuantity(),
            $line->getUnitPriceNet(),
            $line->getDiscountRate(),
            \array_map(static fn (InvoiceLineTax $tax): TaxInput => TaxInput::percentage($tax->getCode(), Rate::fromPercentage($tax->getRate()), $tax->entersVatBase()), $line->getTaxes()),
            null !== $line->getDeduction(),
            self::deducted($line),
            $line->getDiscountAmount(),
            $netsLeft[$position] ?? null,
        ), $documentLines, array_keys($documentLines));
        $corrected = InvoiceType::CreditNote === $invoice->getType() ? $invoice->getCorrectedInvoice() : null;
        $remaining = null === $corrected ? null : $this->remainingWithholdings($corrected, $invoice);
        $stamps = null === $corrected ? null : $this->stampsGivenBack($corrected, $invoice, $completes);
        $documentTaxes = [];
        foreach ($invoice->getDocumentTaxes() as $tax) {
            if (TaxKind::FixedDocument === $tax->getKind()) {
                if (null === $stamps) {
                    $documentTaxes[] = TaxInput::fixed($tax->getCode(), $tax->getAmount() ?? '0');
                } elseif (isset($stamps[$tax->getCode()])) {
                    // A stamp is charged once, on the invoice: a credit note gives back only what it charged, once.
                    $documentTaxes[] = TaxInput::fixed($tax->getCode(), $stamps[$tax->getCode()]);
                }
                continue;
            }
            $rate = Rate::fromPercentage($tax->getRate() ?? '0');
            if (null === $remaining) {
                $documentTaxes[] = TaxInput::withholding($tax->getCode(), $rate, $tax->getThreshold() ?? '0');
                continue;
            }
            // A credit note withholds what its invoice withheld, whatever its own total: its own threshold never decides.
            if (isset($remaining[$tax->getCode()])) {
                [$base, $amount] = $remaining[$tax->getCode()];
                $documentTaxes[] = TaxInput::withholdingCompleting($tax->getCode(), $rate, $base, $amount);
            }
        }

        return new DocumentCalculator()->calculate(new DocumentInput(
            $this->scales->of($company->getCurrency()),
            InvoiceType::CreditNote === $invoice->getType(),
            $invoice->getTaxBasis(),
            $this->pointOf($invoice),
            $lines,
            $documentDiscount,
            $documentTaxes,
            $taxesLeft,
        ));
    }

    /**
     * What a line giving a deposit back subtracts of each of its taxes, by the code the line charges it under.
     *
     * @return array<string, string>
     */
    private static function deducted(InvoiceLine $line): array
    {
        $amounts = [];
        foreach ($line->getTaxes() as $tax) {
            $amount = $tax->getDeductedAmount();
            if (null !== $amount) {
                $amounts[$tax->getCode()] = $amount;
            }
        }

        return $amounts;
    }

    /**
     * What is left of each withholding the corrected invoice charged, by code, as base and amount: the invoice's own,
     * less what its other issued credit notes have already taken. The correction completing a base takes what is left
     * of its amount, so the credit notes of a withheld invoice add up to it exactly (docs/SPEC.md § 8, row 25) rather
     * than to what each of them rounded. A base already taken in full leaves nothing, and a correction beyond it
     * rounds its own share as any document does.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function remainingWithholdings(Invoice $corrected, Invoice $correction): array
    {
        $remaining = [];
        foreach ($corrected->getIssuedFigures()->withholdings ?? [] as $held) {
            $remaining[$held['code']] = [Decimal::absolute(Decimal::of($held['base'])), Decimal::absolute(Decimal::of($held['amount']))];
        }
        foreach ($corrected->getCorrections() as $sibling) {
            // This correction's own figures are what is being worked out here; a draft sibling has none, and took nothing.
            if ($sibling->getId()->equals($correction->getId())) {
                continue;
            }
            foreach ($sibling->getIssuedFigures()->withholdings ?? [] as $held) {
                if (isset($remaining[$held['code']])) {
                    $remaining[$held['code']] = [
                        $remaining[$held['code']][0]->sub(Decimal::absolute(Decimal::of($held['base']))),
                        $remaining[$held['code']][1]->sub(Decimal::absolute(Decimal::of($held['amount']))),
                    ];
                }
            }
        }

        $scale = $this->scales->of($corrected->getCompany()->getCurrency());
        $left = [];
        foreach ($remaining as $code => [$base, $amount]) {
            $spent = $base->compare(0) <= 0 || $amount->compare(0) < 0;
            $left[$code] = [Decimal::format($spent ? Decimal::zero() : $base, $scale), Decimal::format($spent ? Decimal::zero() : $amount, $scale)];
        }

        return $left;
    }

    /** Reads once what each of a company's drafts on a page will ask, so a page costs the same whatever its rows. */
    public function prepare(Company $company): void
    {
        $this->points->ofCompany($company);
        $this->stamps->ofCompany($company);
    }

    /**
     * Where the document's VAT is rounded: where it was when issued or given up; for a credit note, where its invoice's was, so it
     * gives back what that invoice charged; for a draft invoice, the company's choice today.
     */
    public function pointOf(Invoice $invoice): RoundingPoint
    {
        $corrected = $invoice->getCorrectedInvoice();
        if (null !== $corrected) {
            return $invoice->getVatRoundingPoint() ?? $this->points->ofDocument($corrected->getCompany(), $corrected->getVatRoundingPoint(), false);
        }

        return $this->points->ofDocument($invoice->getCompany(), $invoice->getVatRoundingPoint(), InvoiceStatus::Draft === $invoice->getStatus());
    }

    /**
     * What a credit note does with its invoice's stamp: the company's choice. Only a draft is worked out again; one issued
     * or given up reads the figures it had then, so changing the choice never moves one.
     */
    public function stampRuleOf(Invoice $creditNote): StampOnCorrection
    {
        return $this->stamps->ofCompany($creditNote->getCompany());
    }
}
