<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Domain;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\DocumentCalculator;
use App\Fiscal\Domain\Calculation\DocumentInput;
use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\InvalidDocument;
use App\Fiscal\Domain\Calculation\LineInput;
use App\Fiscal\Domain\Calculation\LineTotals;
use App\Fiscal\Domain\Calculation\Rate;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Calculation\TaxInput;
use BcMath\Number;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the calculator refuses, which no pricing vector can express as a total. Each refusal is read by its message: the
 * calculator throws one class for them all, and a document refused by one guard is often refused by a later one too.
 */
final class DocumentCalculatorTest extends TestCase
{
    public function testANegativeQuantityIsRefusedBecauseTheSignBelongsToTheDocument(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('Line 1: a quantity or a unit price is never negative');
        $this->calculate([new LineInput('-1', '10.000', null, [$this->vat('19')])]);
    }

    public function testADiscountRateAboveAHundredIsRefused(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('Line 1: a discount rate lies between 0 and 100');
        $this->calculate([new LineInput('1', '10.000', '101', [$this->vat('19')])]);
    }

    public function testAFixedChargeIsRefusedOnALine(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('Line 1: TIMBRE is not a percentage tax');
        $this->calculate([new LineInput('1', '10.000', null, [TaxInput::fixed('TIMBRE', '1.000')])]);
    }

    public function testAPercentageTaxIsRefusedAtDocumentLevel(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('TVA is a percentage tax, which belongs to lines');
        $this->calculate([new LineInput('1', '10.000')], documentTaxes: [$this->vat('19')]);
    }

    public function testOneCodeNamingTwoRatesIsRefused(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('TVA names two different taxes on one document');
        $this->calculate([
            new LineInput('1', '10.000', null, [$this->vat('19')]),
            new LineInput('1', '10.000', null, [$this->vat('7')]),
        ]);
    }

    public function testADocumentDiscountLargerThanTheDocumentIsRefused(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('A document discount cannot exceed the amount it discounts');
        $this->calculate([new LineInput('1', '10.000', null, [$this->vat('19')])], '10.001');
    }

    public function testADeductionTakesNoLineDiscountBecauseTheDepositAlreadyDid(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('Line 2: a deduction takes no discount');
        $this->calculate([
            new LineInput('1', '100.000', null, [$this->vat('19')]),
            new LineInput('1', '30.000', '10', [$this->vat('19')], deduction: true, deductedTaxes: ['TVA' => '5.700']),
        ]);
    }

    public function testDeductionsBeyondTheDocumentAreRefusedByName(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('The deductions of deposit invoices cannot exceed what the document charges');
        $this->calculate([
            new LineInput('1', '100.000', null, [$this->vat('19')]),
            new LineInput('1', '100.001', null, [$this->vat('19')], deduction: true, deductedTaxes: ['TVA' => '19.000']),
        ]);
    }

    public function testDeductionsEqualToTheDocumentLeaveNothingDue(): void
    {
        $totals = new DocumentCalculator()->calculate(new DocumentInput(3, false, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, [
            new LineInput('1', '100.000', null, [$this->vat('19')]),
            new LineInput('1', '100.000', null, [$this->vat('19')], deduction: true, deductedTaxes: ['TVA' => '19.000']),
        ]));
        self::assertSame('0.000', $totals->amountDue);
    }

    public function testTheDocumentDiscountIsMeasuredAgainstTheChargedLinesAlone(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessageMatches('/discount/');
        $this->calculate([
            new LineInput('1', '100.000', null, [$this->vat('19')]),
            new LineInput('1', '30.000', null, [$this->vat('19')], deduction: true, deductedTaxes: ['TVA' => '5.700']),
        ], '100.001');
    }

    public function testOnlyADeductionStatesWhatADepositCharged(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessageMatches('/only a deduction/');
        $this->calculate([new LineInput('1', '100.000', null, [$this->vat('19')], deductedTaxes: ['TVA' => '19.000'])]);
    }

    public function testWhatADepositChargedIsNeverFinerThanTheCurrency(): void
    {
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('Line 2: the TVA its deposit charged (5.7001) has more decimals than the currency');
        $this->calculate([
            new LineInput('1', '100.000', null, [$this->vat('19')]),
            new LineInput('1', '30.000', null, [$this->vat('19')], deduction: true, deductedTaxes: ['TVA' => '5.7001']),
        ]);
    }

    public function testWhatTheDiscountsSaveIsEveryLineDiscountAndTheDocumentDiscount(): void
    {
        $totals = new DocumentCalculator()->calculate(new DocumentInput(3, false, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, [
            new LineInput('3', '12.500', '10', [$this->vat('19')]),
            new LineInput('2', '20.000', null, [$this->vat('19')], discountAmount: '5.000'),
            new LineInput('1', '8.000', null, [$this->vat('19')]),
        ], '2.000'));

        self::assertSame('10.750', $totals->savings());
    }

    public function testADocumentWithoutAnyDiscountSavesNothing(): void
    {
        $totals = new DocumentCalculator()->calculate(new DocumentInput(3, false, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, [
            new LineInput('1', '8.000', null, [$this->vat('19')]),
        ]));

        self::assertSame('0.000', $totals->savings());
    }

    public function testANegativeFigureRoundingToZeroIsWrittenAsZero(): void
    {
        self::assertSame('0.000', Decimal::format(new Number('-0.0004'), 3));
    }

    /**
     * A correction completing its document takes what is left of each percentage tax, so its corrections add up to what
     * the document charged rather than each rounding alone; spread over its lines as a rate group is.
     */
    public function testACorrectionCompletingItsDocumentTakesWhatIsLeftOfATax(): void
    {
        $line = new LineInput('1', '33.335', null, [$this->vat('19')]);
        $alone = (new DocumentCalculator())->calculate(new DocumentInput(3, true, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, [$line]));
        self::assertSame('-6.334', $alone->taxes[0]->amount);

        $left = (new DocumentCalculator())->calculate(new DocumentInput(3, true, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, [$line, $line], taxesLeft: ['TVA' => '12.666']));
        self::assertSame(['-12.666', '-79.336'], [$left->taxes[0]->amount, $left->amountDue]);
        self::assertSame(['-6.333', '-6.333'], \array_map(static fn ($each) => $each->taxes[0]->amount, $left->lines));
    }

    public function testWhatIsLeftOfATaxIsRefusedOnADocumentEnteredTaxIncluded(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('What is left of a tax is given to a correction entered net of tax only.');
        (new DocumentCalculator())->calculate(new DocumentInput(3, true, TaxBasis::Inclusive, RoundingPoint::PerRateGroup, [new LineInput('1', '39.669', null, [$this->vat('19')])], taxesLeft: ['TVA' => '6.333']));
    }

    /**
     * Three pieces at 10.005 less 10 %: each credited alone rounds to 9.005, three of them 27.015 where the invoice
     * charged 27.014. The note completing the line comes to what is left, its discount taking the difference where the
     * rate made it, its gross where no discount did.
     */
    public function testACorrectionCompletingALineComesToWhatIsLeftOfIt(): void
    {
        $lines = $this->correction([
            new LineInput('1', '10.005', '10', [$this->vat('19')], netLeft: '9.004'),
            new LineInput('1', '10.005', null, [$this->vat('19')], netLeft: '10.004'),
            new LineInput('1', '10.005', null, [$this->vat('19')], discountAmount: '1.001', netLeft: '9.003'),
        ])->lines;

        self::assertSame([['-10.005', '-1.001', '-9.004'], ['-10.004', '0.000', '-10.004'], ['-10.004', '-1.001', '-9.003']], \array_map(static fn (LineTotals $line): array => [$line->amount, $line->discount, $line->net], $lines));
    }

    /** @return iterable<string, array{bool, TaxBasis, LineInput}> */
    public static function linesNothingIsLeftOf(): iterable
    {
        $vat = [TaxInput::percentage('TVA', Rate::fromPercentage('19'))];
        yield 'an invoice' => [false, TaxBasis::Exclusive, new LineInput('1', '10.000', null, $vat, netLeft: '9.999')];
        yield 'a note entered taxes included' => [true, TaxBasis::Inclusive, new LineInput('1', '10.000', null, $vat, netLeft: '9.999')];
        yield 'a deposit taken off' => [true, TaxBasis::Exclusive, new LineInput('1', '10.000', null, $vat, deduction: true, deductedTaxes: ['TVA' => '1.900'], netLeft: '9.999')];
    }

    #[DataProvider('linesNothingIsLeftOf')]
    public function testWhatIsLeftOfALineIsRefusedAnywhereElse(bool $credit, TaxBasis $basis, LineInput $line): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('What is left of a line is given to a line sold, on a correction entered net of tax only.');
        (new DocumentCalculator())->calculate(new DocumentInput(3, $credit, $basis, RoundingPoint::PerRateGroup, [new LineInput('1', '50.000', null, $line->taxes), $line]));
    }

    /** @param list<LineInput> $lines */
    private function correction(array $lines): DocumentTotals
    {
        return (new DocumentCalculator())->calculate(new DocumentInput(3, true, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, $lines));
    }

    private function vat(string $rate): TaxInput
    {
        return TaxInput::percentage('TVA', Rate::fromPercentage($rate));
    }

    /**
     * @param list<LineInput> $lines
     * @param list<TaxInput>  $documentTaxes
     */
    private function calculate(array $lines, ?string $documentDiscount = null, array $documentTaxes = []): void
    {
        (new DocumentCalculator())->calculate(new DocumentInput(3, false, TaxBasis::Exclusive, RoundingPoint::PerRateGroup, $lines, $documentDiscount, $documentTaxes));
    }
}
