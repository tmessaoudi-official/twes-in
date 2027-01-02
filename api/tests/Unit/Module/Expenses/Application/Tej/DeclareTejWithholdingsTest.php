<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Expenses\Application\Tej;

use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Module\Expenses\Application\Tej\DeclareTejWithholdings;
use App\Module\Expenses\Application\Tej\TejDeclarationRefused;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\Model\ExpenseCategory;
use App\Module\Expenses\Domain\Repository\ExpenseRepository;
use App\Module\Expenses\Domain\ValueObject\ExpenseAmountLine;
use App\Module\Expenses\Domain\ValueObject\ExpenseAmounts;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Module\Expenses\Domain\ValueObject\ExpenseStatus;
use App\Module\Expenses\Domain\ValueObject\TejOperationCode;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The month's TEJ declaration (docs/research/tax-data-tunisia.md § 2.2, cahier des charges TEJ of September 2026): one
 * certificate per withholding payment of the month, amounts in millimes, and nothing emitted while a payment lacks
 * what the platform asks for.
 */
final class DeclareTejWithholdingsTest extends TestCase
{
    private \DateTimeImmutable $now;
    private Company $acme;
    private TaxComponent $vat19;
    private ExpenseCategory $purchases;
    private Vendor $sotumag;
    /** @var list<Expense> */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-09-20 09:00:00');
        $this->acme = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->acme->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/B/M/000']), new \DateTimeImmutable());
        $this->vat19 = TaxComponent::create($this->acme, 'TVA19', 'TVA19', TaxFamily::Vat, '19', null, null, false, false, null, 0, 3, $this->now);
        $this->purchases = ExpenseCategory::create($this->acme, 'Achats', null, $this->now);
        $this->sotumag = Vendor::create($this->acme, 'FRN-0001', new VendorProfile(
            'Sotumag',
            legalName: 'Société Tunisienne de Matériel & Gros',
            identifiers: ['matricule_fiscal' => '7654321B/A/M/000'],
            email: 'achats@sotumag.tn',
            phone: '+216 71 000 000',
            address: new PostalAddress('4, rue de Marseille', null, '1000', 'Tunis', 'TN'),
        ), $this->now);
    }

    public function testEachWithholdingPaymentOfTheMonthIsACertificateInMillimes(): void
    {
        $bought = $this->paid('1037.451', '2026-09-12', '1.5', TejOperationCode::Rs7_000001, '2026-08-30');
        $exempt = $this->paid('2000', '2026-09-03', '0', TejOperationCode::Rs7_000006);
        $this->paid('1500', '2026-08-31', '1', TejOperationCode::Rs7_000001, '2026-08-01');
        $this->paid('1500', '2026-10-01', '1', TejOperationCode::Rs7_000001, '2026-09-30', today: '2026-10-01');
        $this->paid('100', '2026-09-05', '0');

        $declaration = $this->declare(2026, 9);

        self::assertSame(['1234567A', 'PM', 2026, 9, '1234567A-2026-09-0.xml'], [$declaration->declarant, $declaration->declarantCategory, $declaration->year, $declaration->month, $declaration->fileName()]);
        self::assertSame([$exempt->getId()->toRfc4122(), $bought->getId()->toRfc4122()], \array_map(static fn ($certificate) => $certificate->reference, $declaration->certificates), 'this month\'s payments by day; neither last month\'s, next month\'s, nor one nobody declares');

        $certificate = $declaration->certificates[1];
        self::assertSame(['7654321B', 'PM', 'Société Tunisienne de Matériel & Gros', '4, rue de Marseille, 1000 Tunis', 'achats@sotumag.tn', '+216 71 000 000'], [$certificate->beneficiary, $certificate->beneficiaryCategory, $certificate->beneficiaryName, $certificate->beneficiaryAddress, $certificate->beneficiaryEmail, $certificate->beneficiaryPhone]);
        self::assertSame('2026-09-12', $certificate->paidOn->format('Y-m-d'));
        $operation = $certificate->operations[0];
        // 1037.451 net, 19 % is 197.11569 → 197.116, gross 1234.567, 1.5 % of it 18.518505 → 18.519, handed 1216.048.
        self::assertSame(
            [TejOperationCode::Rs7_000001, 2026, 1037451, '1.5', '19', 197116, 1234567, 18519, 1216048],
            [$operation->code, $operation->invoiceYear, $operation->amountNet, $operation->withholdingRate, $operation->vatRate, $operation->vatAmount, $operation->amountGross, $operation->withheld, $operation->netPaid],
        );
        self::assertSame(2026, $operation->invoiceYear, 'the year of the supplier\'s invoice, not of the payment');

        $zero = $declaration->certificates[0]->operations[0];
        self::assertSame([TejOperationCode::Rs7_000006, '0', 0, 2380000, 2380000], [$zero->code, $zero->withholdingRate, $zero->withheld, $zero->amountGross, $zero->netPaid], 'an exempt supplier is declared at 0 %');
    }

    /**
     * A bill at two VAT rates is one certificate of two operations, each withheld on its own amount taxes included:
     * FODEC inside the 19 % part's amount excluding VAT, the stamp in neither (docs/research/tax-data-tunisia.md § 2.2).
     */
    public function testABillAtTwoRatesIsOneCertificateOfAnOperationARateEachWithheldOnItsOwnAmount(): void
    {
        $fodec = TaxComponent::create($this->acme, 'FODEC', 'FODEC', TaxFamily::Levy, '1', null, null, true, false, null, 1, 3, $this->now);
        $vat7 = TaxComponent::create($this->acme, 'TVA7', 'TVA7', TaxFamily::Vat, '7', null, null, false, false, null, 2, 3, $this->now);
        $stamp = TaxComponent::create($this->acme, 'TIMBRE', 'Timbre', TaxFamily::Stamp, null, '1.000', null, false, false, null, 3, 3, $this->now);
        $bill = new ExpenseAmounts([new ExpenseAmountLine('1000', [$this->vat19, $fodec], 3), new ExpenseAmountLine('200', [$vat7], 3)], [$stamp]);
        $expense = Expense::create($this->acme, new ExpenseDetails(new \DateTimeImmutable('2026-09-01'), 'Quincaillerie', 'F-77'), $bill, $this->sotumag, $this->purchases, 3, RoundingPoint::PerRateGroup, $this->now);
        $expense->record($this->now);
        $expense->pay(PaymentMethod::Transfer, new \DateTimeImmutable('2026-09-10'), new \DateTimeImmutable('2026-09-20'), $this->now, '1.5', 3, TejOperationCode::Rs7_000001);
        $this->stored[] = $expense;

        $certificates = $this->declare(2026, 9)->certificates;

        self::assertCount(1, $certificates);
        // 1010 with FODEC at 19 % is 191.900, 1201.900 in all, 1.5 % of it 18.0285 → 18.029; 200 at 7 % is 214.000, 3.210.
        self::assertSame(
            [['19', 1010000, 191900, 1201900, 18029, 1183871], ['7', 200000, 14000, 214000, 3210, 210790]],
            \array_map(static fn ($operation): array => [$operation->vatRate, $operation->amountNet, $operation->vatAmount, $operation->amountGross, $operation->withheld, $operation->netPaid], $certificates[0]->operations),
        );
        self::assertSame('21.239', $expense->getWithholdingAmount(), 'what the payment withheld is what the certificate declares');
        self::assertSame(['amountNet' => 1210000, 'vatAmount' => 205900, 'amountGross' => 1415900, 'withheld' => 21239, 'netPaid' => 1394661], $certificates[0]->totals(), 'the stamp is in no operation');
    }

    /**
     * A payment made by a release that split the bill otherwise keeps what it withheld, to the millime: that is what the
     * supplier was paid without and what the books say, so the certificate declares it, never a figure worked out again.
     */
    public function testACertificateDeclaresWhatThePaymentKeptNotWhatTodaysSplitWouldWithhold(): void
    {
        $fodec = TaxComponent::create($this->acme, 'FODEC', 'FODEC', TaxFamily::Levy, '1', null, null, true, false, null, 1, 3, $this->now);
        $vat7 = TaxComponent::create($this->acme, 'TVA7', 'TVA7', TaxFamily::Vat, '7', null, null, false, false, null, 2, 3, $this->now);
        // FODEC printed 8.329 where 8.328 is worked out: 1000.950 taxes included, 1 % of it 10.0095, rounded up today.
        $bill = new ExpenseAmounts([new ExpenseAmountLine('832.806', [$this->vat19, $fodec], 3), new ExpenseAmountLine('100', [$vat7], 3)], [], ['FODEC' => '8.329']);
        $expense = Expense::create($this->acme, new ExpenseDetails(new \DateTimeImmutable('2026-09-01'), 'Quincaillerie', 'F-78'), $bill, $this->sotumag, $this->purchases, 3, RoundingPoint::PerRateGroup, $this->now);
        $expense->record($this->now);
        $expense->pay(PaymentMethod::Transfer, new \DateTimeImmutable('2026-09-10'), new \DateTimeImmutable('2026-09-20'), $this->now, '1', 3, TejOperationCode::Rs7_000002);
        self::assertSame('11.080', $expense->getWithholdingAmount());
        // As stored by the release that counted the printed millime apart.
        new \ReflectionProperty(Expense::class, 'withholdingAmount')->setValue($expense, '11.079');
        $this->stored[] = $expense;

        $certificate = $this->declare(2026, 9)->certificates[0];

        self::assertSame(
            [[1000950, 10009, 990941], [107000, 1070, 105930]],
            \array_map(static fn ($operation): array => [$operation->amountGross, $operation->withheld, $operation->netPaid], $certificate->operations),
            'the millime is the largest part\'s, what the other withheld untouched',
        );
        self::assertSame(11079, $certificate->totals()['withheld']);
    }

    public function testTheInvoiceYearIsTheExpensesOwn(): void
    {
        $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000002, '2025-12-30');

        self::assertSame(2025, $this->declare(2026, 9)->certificates[0]->operations[0]->invoiceYear);
    }

    public function testAPaymentMissingWhatThePlatformAsksForStopsTheWholeMonthAndIsNamed(): void
    {
        $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000002);
        $uncoded = $this->paid('1500', '2026-09-03', '1');
        $anonymous = $this->paid('1500', '2026-09-04', '1', TejOperationCode::Rs7_000001, vendor: false);
        $bare = Vendor::create($this->acme, 'FRN-0002', new VendorProfile('Kiosque', email: 'ali!compta@exemple.tn'), $this->now);
        $unreachable = $this->paid('1500', '2026-09-05', '1.125', TejOperationCode::Rs7_000001, vendor: $bare);

        $refused = $this->refused(2026, 9);

        self::assertSame(['incomplete_expenses', ['count' => 3]], [$refused->reason, $refused->params]);
        self::assertSame([
            $uncoded->getId()->toRfc4122() => ['operation_code_missing'],
            $anonymous->getId()->toRfc4122() => ['vendor_missing'],
            $unreachable->getId()->toRfc4122() => ['vendor_matricule_missing', 'vendor_address_missing', 'vendor_email_unaccepted', 'vendor_phone_missing', 'withholding_rate_too_precise'],
        ], array_column($refused->expenses, 'problems', 'expenseId'));
        self::assertSame(['expenseId', 'paidOn', 'description', 'reference', 'vendorName', 'problems'], array_keys($refused->expenses[0]));
    }

    public function testAVendorWhoseMatriculeNamesNoKnownCategoryIsNamed(): void
    {
        $odd = Vendor::create($this->acme, 'FRN-0003', new VendorProfile('Odd', identifiers: ['matricule_fiscal' => '7654321B/A/X/000'], email: 'a@b.tn', phone: '71 000 000', address: new PostalAddress('1 rue', null, null, 'Tunis')), $this->now);
        $expense = $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000002, vendor: $odd);

        self::assertSame([$expense->getId()->toRfc4122() => ['vendor_category_unknown']], array_column($this->refused(2026, 9)->expenses, 'problems', 'expenseId'));
    }

    /**
     * A payment recorded to a vendor merged away since is declared under that vendor, with what its frozen card lacks,
     * or wrote as the platform takes none, said by the vendor kept: the same business, whose card can still be completed.
     */
    public function testWhatAVendorMergedAwayLacksIsSaidByTheVendorKept(): void
    {
        $quick = Vendor::create($this->acme, 'FRN-0002', new VendorProfile('Sotumag Sfax', email: 'ali!compta@exemple.tn', phone: '+216 74 000 000'), $this->now);
        $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000001, vendor: $quick);
        self::mergedInto($quick, $this->sotumag);

        $certificate = $this->declare(2026, 9)->certificates[0];

        self::assertSame(
            ['7654321B', 'PM', 'Sotumag Sfax', '4, rue de Marseille, 1000 Tunis', 'achats@sotumag.tn', '+216 74 000 000'],
            [$certificate->beneficiary, $certificate->beneficiaryCategory, $certificate->beneficiaryName, $certificate->beneficiaryAddress, $certificate->beneficiaryEmail, $certificate->beneficiaryPhone],
        );
    }

    /** What neither card says stops the month on the vendor kept, the one of the two that can be completed. */
    public function testWhatNeitherCardSaysIsAskedOfTheVendorKept(): void
    {
        $kept = Vendor::create($this->acme, 'FRN-0004', new VendorProfile('Kiosque du Lac', email: 'ali!compta@exemple.tn'), $this->now);
        $quick = Vendor::create($this->acme, 'FRN-0005', new VendorProfile('Kiosque', phone: '71 000 000'), $this->now);
        $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000001, vendor: $quick);
        self::mergedInto($quick, $kept);

        $refused = $this->refused(2026, 9)->expenses;

        self::assertSame([['Kiosque du Lac', ['vendor_matricule_missing', 'vendor_address_missing', 'vendor_email_unaccepted']]], \array_map(static fn (array $expense): array => [$expense['vendorName'], $expense['problems']], $refused));
    }

    public function testACompanyWithoutItsMatriculeOrOutsideTunisiaOrWithNothingToDeclareIsRefused(): void
    {
        self::assertSame(['nothing_to_declare', ['year' => 2026, 'month' => 9]], [($r = $this->refused(2026, 9))->reason, $r->params]);

        $this->paid('1500', '2026-09-02', '1', TejOperationCode::Rs7_000002);
        $this->acme->reviseProfile(new CompanyProfile(legalName: 'Acme SARL'), new \DateTimeImmutable());
        self::assertSame('company_matricule_missing', $this->refused(2026, 9)->reason);
        $this->acme->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/B/Q/000']), new \DateTimeImmutable());
        self::assertSame('company_matricule_unreadable', $this->refused(2026, 9)->reason);

        $french = new Company('Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        try {
            (new DeclareTejWithholdings($this->repository()))->declare($french, 2026, 9);
            self::fail('a French company was declared to TEJ');
        } catch (TejDeclarationRefused $refused) {
            self::assertSame(['not_declared_to_tej', ['preset' => 'FR']], [$refused->reason, $refused->params]);
        }
    }

    /** @param Vendor|bool $vendor false for none: a payment that withheld from nobody named, as earlier releases took it */
    private function paid(string $net, string $paidOn, string $rate, ?TejOperationCode $code = null, string $date = '2026-09-01', string $today = '2026-09-20', Vendor|bool $vendor = true): Expense
    {
        $from = $vendor instanceof Vendor ? $vendor : $this->sotumag;
        $expense = Expense::create($this->acme, new ExpenseDetails(new \DateTimeImmutable($date), 'Achat '.$net, 'F-'.$net), ExpenseAmounts::one($net, 3, $this->vat19), $from, $this->purchases, 3, RoundingPoint::PerRateGroup, $this->now);
        $expense->record($this->now);
        $expense->pay(PaymentMethod::Transfer, new \DateTimeImmutable($paidOn), new \DateTimeImmutable($today), $this->now, $rate, 3, $code);
        self::assertSame(ExpenseStatus::Paid, $expense->getStatus());
        if (false === $vendor) {
            new \ReflectionProperty(Expense::class, 'vendor')->setValue($expense, null);
        }
        $this->stored[] = $expense;

        return $expense;
    }

    /** The records engine writes the link and switches the vendor off, as no method of the vendor does. */
    private static function mergedInto(Vendor $merged, Vendor $kept): void
    {
        new \ReflectionProperty(Vendor::class, 'mergedInto')->setValue($merged, $kept);
        new \ReflectionProperty(Vendor::class, 'isActive')->setValue($merged, false);
    }

    private function declare(int $year, int $month): \App\Module\Expenses\Application\Tej\TejDeclaration
    {
        return (new DeclareTejWithholdings($this->repository()))->declare($this->acme, $year, $month);
    }

    private function refused(int $year, int $month): TejDeclarationRefused
    {
        try {
            $this->declare($year, $month);
        } catch (TejDeclarationRefused $refused) {
            return $refused;
        }
        self::fail('the declaration was not refused');
    }

    private function repository(): ExpenseRepository
    {
        $stored = &$this->stored;

        return new class($stored) implements ExpenseRepository {
            /** @param list<Expense> $stored */
            public function __construct(private array &$stored)
            {
            }

            public function paidBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): array
            {
                $paid = array_values(array_filter($this->stored, static fn (Expense $e): bool => $e->getCompany()->getId()->equals($companyId) && null !== $e->getPaidOn() && $e->getPaidOn() >= $from && $e->getPaidOn() < $until));
                usort($paid, static fn (Expense $a, Expense $b): int => [$a->getPaidOn(), $a->getCreatedAt()] <=> [$b->getPaidOn(), $b->getCreatedAt()]);

                return $paid;
            }

            public function recordedGrossBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): string
            {
                throw new \LogicException('not used');
            }

            public function search(Uuid $companyId, ExpenseSearch $search, PageRequest $page): Page
            {
                throw new \LogicException('not used');
            }

            public function statusCounts(Uuid $companyId, ExpenseSearch $search): array
            {
                throw new \LogicException('not used');
            }

            public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Expense
            {
                return null;
            }

            public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Expense
            {
                return null;
            }

            public function save(Expense $expense): void
            {
            }
        };
    }
}
