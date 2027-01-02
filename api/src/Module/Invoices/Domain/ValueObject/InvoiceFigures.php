<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\ValueObject;

use App\Fiscal\Domain\Calculation\ChargeTotal;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\LineTax;
use App\Fiscal\Domain\Calculation\LineTotals;
use App\Fiscal\Domain\Calculation\TaxTotal;

/**
 * Every figure an invoice or a credit note prints (docs/SPEC.md § 7, 2026-09-14): a draft's worked out on every read,
 * an issued document's as issuing wrote them, a draft given up's as cancelling kept them. Amounts are decimal strings,
 * rates percentages with three decimals.
 */
final readonly class InvoiceFigures
{
    /**
     * @param list<array{code: string, rate: string, base: string, amount: string}> $taxes        each line tax over the lines carrying it
     * @param list<array{code: string, amount: string}>                             $fixedTaxes   the fixed charges, outside every tax base
     * @param list<array{code: string, rate: string, base: string, amount: string}> $withholdings the withholdings whose threshold the document reaches
     * @param list<array{net: string, tax: string, gross: string}>                  $lines        in the document's order
     */
    public function __construct(
        public string $subtotalNet,
        public string $documentDiscount,
        public string $totalNet,
        public array $taxes,
        public string $totalTax,
        public array $fixedTaxes,
        public string $total,
        public array $withholdings,
        public string $withholdingAmount,
        public string $amountDue,
        public array $lines,
        public string $amountPaid = '0.000',
        public string $amountCredited = '0.000',
        /** What the discounts take off, in the prices' terms; null on a document issued before it was kept. */
        public ?string $savings = null,
    ) {
    }

    /** What the calculator worked out, nothing paid or credited yet, at the currency's scale. */
    public static function of(DocumentTotals $totals, int $scale): self
    {
        $tax = static fn (TaxTotal $each): array => ['code' => $each->code, 'rate' => Decimal::format(Decimal::of($each->rate->percentage()), 3), 'base' => $each->base, 'amount' => $each->amount];

        return new self(
            $totals->subtotalNet,
            $totals->documentDiscount,
            $totals->netAfterDocumentDiscount,
            \array_map($tax, $totals->taxes),
            $totals->totalTax,
            \array_map(static fn (ChargeTotal $charge): array => ['code' => $charge->code, 'amount' => $charge->amount], $totals->fixedCharges),
            $totals->total,
            \array_map($tax, $totals->withholdings),
            Decimal::format(Decimal::sum(\array_map(static fn (TaxTotal $each) => Decimal::of($each->amount), $totals->withholdings)), $scale),
            $totals->amountDue,
            \array_map(static function (LineTotals $line) use ($scale): array {
                $lineTax = Decimal::round(Decimal::sum(\array_map(static fn (LineTax $each) => Decimal::of($each->amount), $line->taxes)), $scale);

                return ['net' => $line->net, 'tax' => Decimal::format($lineTax, $scale), 'gross' => Decimal::format(Decimal::sum([Decimal::of($line->net), $lineTax]), $scale)];
            }, $totals->lines),
            savings: $totals->savings(),
        )->atScale($scale);
    }

    /** @return array<string, mixed> as a draft given up keeps them, nothing paid or credited */
    public function toArray(): array
    {
        return [
            'subtotalNet' => $this->subtotalNet,
            'documentDiscount' => $this->documentDiscount,
            'totalNet' => $this->totalNet,
            'taxes' => $this->taxes,
            'totalTax' => $this->totalTax,
            'fixedTaxes' => $this->fixedTaxes,
            'total' => $this->total,
            'withholdings' => $this->withholdings,
            'withholdingAmount' => $this->withholdingAmount,
            'amountDue' => $this->amountDue,
            'lines' => $this->lines,
            'savings' => $this->savings,
        ];
    }

    /** @param array<string, mixed> $stored what `toArray` gave */
    public static function ofStored(array $stored): self
    {
        $rated = static fn (array $each): array => ['code' => self::text($each, 'code'), 'rate' => self::text($each, 'rate'), 'base' => self::text($each, 'base'), 'amount' => self::text($each, 'amount')];

        return new self(
            self::text($stored, 'subtotalNet'),
            self::text($stored, 'documentDiscount'),
            self::text($stored, 'totalNet'),
            \array_map($rated, self::rows($stored, 'taxes')),
            self::text($stored, 'totalTax'),
            \array_map(static fn (array $each): array => ['code' => self::text($each, 'code'), 'amount' => self::text($each, 'amount')], self::rows($stored, 'fixedTaxes')),
            self::text($stored, 'total'),
            \array_map($rated, self::rows($stored, 'withholdings')),
            self::text($stored, 'withholdingAmount'),
            self::text($stored, 'amountDue'),
            \array_map(static fn (array $each): array => ['net' => self::text($each, 'net'), 'tax' => self::text($each, 'tax'), 'gross' => self::text($each, 'gross')], self::rows($stored, 'lines')),
            savings: isset($stored['savings']) ? self::text($stored, 'savings') : null,
        );
    }

    /** @param array<array-key, mixed> $stored */
    private static function text(array $stored, string $key): string
    {
        $value = $stored[$key] ?? null;

        return \is_string($value) ? $value : throw new \LogicException(\sprintf('A stored figure has no %s.', $key));
    }

    /**
     * @param array<array-key, mixed> $stored
     *
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $stored, string $key): array
    {
        $rows = $stored[$key] ?? null;

        return \is_array($rows) ? array_values(array_filter($rows, \is_array(...))) : throw new \LogicException(\sprintf('Stored figures have no %s.', $key));
    }

    /** Whether the document took a discount off its lines: a credit note gives one back without typing any. */
    public function hasDocumentDiscount(): bool
    {
        return 0 !== Decimal::of($this->documentDiscount)->compare(0);
    }

    /**
     * « Net à payer »: the total less what is withheld at source, the figure the paid, credited and left amounts add up
     * to. Read after `atScale`: a difference of two amounts keeps their decimals.
     */
    public function netToPay(): string
    {
        return (string) Decimal::of($this->total)->sub(Decimal::of($this->withholdingAmount));
    }

    /** Whether a payment or a credit note has moved what is left to pay since the document was issued. */
    public function amountLeftDiffers(): bool
    {
        return 0 !== Decimal::of($this->netToPay())->compare(Decimal::of($this->amountDue));
    }

    /** The same figures written with the currency's number of decimals, as a stored column may hold more. */
    public function atScale(int $scale): self
    {
        $amount = static fn (string $value): string => Decimal::format(Decimal::of($value), $scale);

        return new self(
            $amount($this->subtotalNet),
            $amount($this->documentDiscount),
            $amount($this->totalNet),
            self::rated($this->taxes, $scale),
            $amount($this->totalTax),
            \array_map(static fn (array $charge): array => ['code' => $charge['code'], 'amount' => $amount($charge['amount'])], $this->fixedTaxes),
            $amount($this->total),
            self::rated($this->withholdings, $scale),
            $amount($this->withholdingAmount),
            $amount($this->amountDue),
            \array_map(static fn (array $line): array => ['net' => $amount($line['net']), 'tax' => $amount($line['tax']), 'gross' => $amount($line['gross'])], $this->lines),
            $amount($this->amountPaid),
            $amount($this->amountCredited),
            null === $this->savings ? null : $amount($this->savings),
        );
    }

    /**
     * @param list<array{code: string, rate: string, base: string, amount: string}> $taxes
     *
     * @return list<array{code: string, rate: string, base: string, amount: string}>
     */
    private static function rated(array $taxes, int $scale): array
    {
        return \array_map(static fn (array $each): array => [
            'code' => $each['code'],
            'rate' => $each['rate'],
            'base' => Decimal::format(Decimal::of($each['base']), $scale),
            'amount' => Decimal::format(Decimal::of($each['amount']), $scale),
        ], $taxes);
    }
}
