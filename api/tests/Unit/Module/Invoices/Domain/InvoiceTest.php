<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Domain;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceTax;
use App\Module\Invoices\Domain\ValueObject\Deduction;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Module\Invoices\Domain\ValueObject\PurchaseAttestation;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Service\LotCode;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\KeptNames;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class InvoiceTest extends TestCase
{
    private \DateTimeImmutable $now;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private Company $company;
    private Company $globex;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-09-15 09:00:00');
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new \Symfony\Component\Clock\MockClock($this->now));
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $provision->handle($this->company);
        $provision->handle($this->globex);
    }

    public function testADraftInvoiceHoldsItsLinesDiscountsAndDocumentTaxesAsTheyStandToday(): void
    {
        $customer = $this->customer($this->company);
        $header = new InvoiceHeader(new \DateTimeImmutable('2026-09-10 17:00:00'), 45, ' PO-77 ', 'Merci', 'VIP', '12.5');

        $invoice = Invoice::create($this->company, $this->establishment(), $customer, $header, [
            new InvoiceLineDetails($this->product($this->company), 'Portable 14"', '2', $this->unit('C62'), '1250', '10', [$this->tax('FODEC'), $this->tax('TVA19')]),
            new InvoiceLineDetails(null, 'Pose', '1.5', $this->unit('HUR'), '40', null, []),
        ], [$this->tax('TIMBRE'), $this->tax('RS1')], $this->now);

        self::assertSame([InvoiceType::Invoice, InvoiceStatus::Draft, null, null], [$invoice->getType(), $invoice->getStatus(), $invoice->getNumber(), $invoice->getCorrectedInvoice()]);
        $kept = $invoice->getHeader();
        self::assertSame(['2026-09-10', 45, 'PO-77', 'Merci', 'VIP', '12.500'], [$kept->supplyDate?->format('Y-m-d'), $kept->paymentTermsDays, $kept->customerReference, $kept->notesPrinted, $kept->notesInternal, $kept->discountAmount]);
        $lines = $invoice->getLines();
        self::assertSame([1, 2], [$lines[0]->getPosition(), $lines[1]->getPosition()]);
        self::assertSame(['2.000', '1250.0000', '10.000'], [$lines[0]->getQuantity(), $lines[0]->getUnitPriceNet(), $lines[0]->getDiscountRate()]);
        self::assertNull($lines[1]->getDiscountRate(), 'no discount is no rate, not a zero rate');
        self::assertSame(['FODEC', 'TVA19'], \array_map(static fn ($tax): string => $tax->getCode(), $lines[0]->getTaxes()));
        $documentTaxes = \array_map(static fn (InvoiceTax $tax): array => [$tax->getPosition(), $tax->getCode(), $tax->getKind(), $tax->getRate(), $tax->getAmount(), $tax->getThreshold()], $invoice->getDocumentTaxes());
        self::assertSame([
            [1, 'TIMBRE', TaxKind::FixedDocument, null, '1.000', null],
            [2, 'RS1', TaxKind::WithholdingTotal, '1.000', null, '1000.000'],
        ], $documentTaxes);
    }

    public function testALineDiscountIsAPercentageFromZeroToAHundredWithThreeDecimals(): void
    {
        foreach (['-1', '100.001', '12.3456', 'ten'] as $rate) {
            $this->assertRefused('discountRate', fn () => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', $rate, []), $rate);
        }
        self::assertSame('100.000', new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', '100', [])->discountRate);
        self::assertSame('0.000', new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', '0', [])->discountRate);
        self::assertNull(new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', ' ', [])->discountRate);
    }

    public function testALineCountsInItsUnitAtAPriceAndCarriesOnlyLineTaxesEachOnce(): void
    {
        $this->assertRefused('quantity', fn () => new InvoiceLineDetails(null, 'Pièce', '1.5', $this->unit('C62'), '10', null, []));
        $this->assertRefused('quantity', fn () => new InvoiceLineDetails(null, 'Pièce', '0', $this->unit('C62'), '10', null, []));
        $this->assertRefused('unitPriceNet', fn () => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '-1', null, []));
        $this->assertRefused('description', fn () => new InvoiceLineDetails(null, ' ', '1', $this->unit('C62'), '10', null, []));
        $this->assertRefused('taxComponentIds', fn () => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TIMBRE')]));
        $this->assertRefused('taxComponentIds', fn () => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TVA19'), $this->tax('TVA19')]));
    }

    public function testAHeaderKeepsItsTermsDiscountAndTextsWithinBounds(): void
    {
        foreach ([-1, 366] as $days) {
            $this->assertRefused('paymentTermsDays', static fn () => new InvoiceHeader(paymentTermsDays: $days), (string) $days);
        }
        foreach (['-1', '1.0001', 'x', '100000000000'] as $amount) {
            $this->assertRefused('discountAmount', static fn () => new InvoiceHeader(discountAmount: $amount), $amount);
        }
        $this->assertRefused('customerReference', static fn () => new InvoiceHeader(customerReference: str_repeat('a', 65)));
        $this->assertRefused('notesPrinted', static fn () => new InvoiceHeader(notesPrinted: str_repeat('a', 5001)));
        $this->assertRefused('notesInternal', static fn () => new InvoiceHeader(notesInternal: str_repeat('a', 5001)));
        $empty = new InvoiceHeader(null, 0, '', ' ', null, ' ');
        self::assertSame([0, null, null, null, null], [$empty->paymentTermsDays, $empty->customerReference, $empty->notesPrinted, $empty->notesInternal, $empty->discountAmount]);
        self::assertSame('0.000', new InvoiceHeader(discountAmount: '0')->discountAmount);
    }

    public function testAPurchaseAttestationIsANumberAndADayAndADraftKeepsIt(): void
    {
        $attestation = new PurchaseAttestation(' AT-2026/12 ', new \DateTimeImmutable('2026-11-02 23:30', new \DateTimeZone('Africa/Tunis')));
        self::assertSame(['AT-2026/12', '2026-11-02'], [$attestation->number, $attestation->date->format('Y-m-d')]);
        $this->assertRefusedFor('purchaseAttestationNumber', 'value_required', static fn () => new PurchaseAttestation(" \u{200B}", new \DateTimeImmutable('2026-11-02')));
        $this->assertRefusedFor('purchaseAttestationNumber', 'invalid_text', static fn () => new PurchaseAttestation(str_repeat('a', PurchaseAttestation::NUMBER_MAX + 1), new \DateTimeImmutable('2026-11-02')));

        $header = new InvoiceHeader(purchaseAttestation: $attestation);
        self::assertSame(['purchaseAttestation'], $header->differencesFrom(new InvoiceHeader()));
        self::assertSame([], $header->differencesFrom(new InvoiceHeader(purchaseAttestation: new PurchaseAttestation('AT-2026/12', new \DateTimeImmutable('2026-11-02')))));
        self::assertSame(['purchaseAttestation'], $header->differencesFrom(new InvoiceHeader(purchaseAttestation: new PurchaseAttestation('AT-2026/12', new \DateTimeImmutable('2026-11-03')))));
        self::assertTrue($attestation->equals($header->withReceiver(Receiver::named('Sami'))->purchaseAttestation), 'naming who received keeps it');

        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), $header, [], [], $this->now);
        self::assertTrue($attestation->equals($invoice->getHeader()->purchaseAttestation));
        $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [], [], $this->now);
        self::assertNull($invoice->getHeader()->purchaseAttestation);
    }

    public function testADocumentCarriesFixedChargesAndWithholdingsEachOnceAndNoLineTax(): void
    {
        $customer = $this->customer($this->company);
        $this->assertRefused('documentTaxComponentIds', fn () => Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [], [$this->tax('TVA19')], $this->now));
        $this->assertRefused('documentTaxComponentIds', fn () => Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [], [$this->tax('TIMBRE'), $this->tax('TIMBRE')], $this->now));
    }

    public function testEverythingAnInvoiceNamesBelongsToItsCompany(): void
    {
        $mine = $this->customer($this->company);
        $theirEstablishment = $this->establishments->ofCompany($this->globex->getId())[0];

        $this->assertRefused('establishmentId', fn () => Invoice::create($this->company, $theirEstablishment, $mine, new InvoiceHeader(), [], [], $this->now));
        $this->assertRefused('customerId', fn () => Invoice::create($this->company, $this->establishment(), $this->customer($this->globex), new InvoiceHeader(), [], [], $this->now));
        $this->assertRefused('lines[0].productId', fn () => Invoice::create($this->company, $this->establishment(), $mine, new InvoiceHeader(), [$this->pieceLine($this->product($this->globex))], [], $this->now));
        $this->assertRefused('lines[0].unitId', fn () => Invoice::create($this->company, $this->establishment(), $mine, new InvoiceHeader(), [$this->pieceLine(unit: $this->unit('C62', $this->globex))], [], $this->now));
        $this->assertRefused('lines[0].taxComponentIds', fn () => Invoice::create($this->company, $this->establishment(), $mine, new InvoiceHeader(), [$this->pieceLine(taxes: [$this->tax('TVA19', $this->globex)])], [], $this->now));
        $this->assertRefused('documentTaxComponentIds', fn () => Invoice::create($this->company, $this->establishment(), $mine, new InvoiceHeader(), [], [$this->tax('TIMBRE', $this->globex)], $this->now));
    }

    public function testARevisionNamesTheFieldsItChangedAndLeavesAnIdenticalInvoiceAlone(): void
    {
        $customer = $this->customer($this->company);
        $lines = [new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TVA19')])];
        $invoice = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(customerReference: 'PO-1'), $lines, [$this->tax('TIMBRE')], $this->now);
        $later = $this->now->modify('+1 hour');

        self::assertSame([], $invoice->revise($this->establishment(), $customer, new InvoiceHeader(customerReference: 'PO-1'), $lines, [$this->tax('TIMBRE')], $later));
        self::assertEquals($this->now, $invoice->getUpdatedAt(), 'an identical revision changes nothing');

        $changed = $invoice->revise($this->establishment(), $this->customer($this->company, 'CLI-0002'), new InvoiceHeader(paymentTermsDays: 10, customerReference: 'PO-1', discountAmount: '1'), [
            new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', '5', [$this->tax('TVA19')]),
        ], [], $later);

        self::assertSame(['customerId', 'paymentTermsDays', 'discountAmount', 'documentTaxComponentIds', 'lines'], $changed);
        self::assertSame(['5.000', []], [$invoice->getLines()[0]->getDiscountRate(), $invoice->getDocumentTaxes()]);
        self::assertEquals($later, $invoice->getUpdatedAt());
    }

    public function testADraftIsCancelledOnceAndThenNeverRevised(): void
    {
        $customer = $this->customer($this->company);
        $invoice = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [], [], $this->now);

        $invoice->cancel($this->now);

        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
        $this->expectException(InvoiceTransitionRefused::class);
        try {
            $invoice->revise($this->establishment(), $customer, new InvoiceHeader(customerReference: 'late'), [], [], $this->now);
            self::fail('a cancelled invoice was revised');
        } catch (InvoiceNotDraft) {
        }
        $invoice->cancel($this->now);
    }

    public function testIssuingNumbersADraftFixesItsFiguresAndSnapshotsWhatItPrints(): void
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine(taxes: [$this->tax('TVA19')])], [$this->tax('TIMBRE')], $this->now);
        $issuedBy = Uuid::v7();
        $asked = 0;

        $invoice->issue(
            new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', new \DateTimeImmutable('2026-09-15 23:30:00'), 30, 'en', ['fiscal.mention.tn.export'], 'Pénalité de retard : 1 %', 'Merci', $issuedBy, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)),
            function (Invoice $issuing) use (&$asked): \App\Module\Invoices\Domain\ValueObject\InvoiceFigures {
                ++$asked;

                return $this->figures();
            },
            $this->now,
        );

        self::assertSame(1, $asked, 'the figures are worked out once, as issuing fixes them');
        self::assertSame([InvoiceStatus::Issued, 'FAC-2026-00001', '2026-09-15', '2026-10-15', 30], [$invoice->getStatus(), $invoice->getNumber(), $invoice->getIssueDate()?->format('Y-m-d'), $invoice->getDueDate()?->format('Y-m-d'), $invoice->getHeader()->paymentTermsDays]);
        self::assertSame(['en', ['fiscal.mention.tn.export'], 'Pénalité de retard : 1 %', 'Merci'], [$invoice->getLanguage(), $invoice->getMentionKeys(), $invoice->getLatePenaltyText(), $invoice->getFooter()]);
        self::assertSame('CLI-0001', $invoice->getCustomerSnapshot()?->number);
        self::assertTrue($issuedBy->equals($invoice->getIssuedBy()));
        self::assertEquals($this->figures(), $invoice->getIssuedFigures());
        $events = $invoice->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $events[0]);
        self::assertSame(['FAC-2026-00001', InvoiceType::Invoice, []], [$events[0]->number, $events[0]->type, $events[0]->sourceDeliveryNoteLineIds]);

        foreach ([
            'issued again' => fn () => $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00002', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(), $this->now),
            'revised' => fn () => $invoice->revise($this->establishment(), $this->customer($this->company), new InvoiceHeader(), [], [], $this->now),
        ] as $case => $attempt) {
            try {
                $attempt();
                self::fail("an issued invoice was $case");
            } catch (InvoiceNotDraft) {
            }
        }
        $this->expectException(InvoiceTransitionRefused::class);
        $invoice->cancel($this->now);
    }

    public function testIssuingFreezesTheSellerAsTheDocumentPrintsIt(): void
    {
        $this->company->reviseProfile(new \App\Tenancy\Domain\ValueObject\CompanyProfile(legalName: 'Acme SARL', addressLine1: '10 rue de Marseille', city: 'Tunis'), new \DateTimeImmutable());
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine(taxes: [$this->tax('TVA19')])], [], $this->now);
        self::assertNull($invoice->getSellerSnapshot(), 'a draft prints the seller as it is today');

        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(), $this->now);
        $this->company->reviseProfile(new \App\Tenancy\Domain\ValueObject\CompanyProfile(legalName: 'Acme Holding SA', addressLine1: '1 avenue de France', city: 'Sousse'), new \DateTimeImmutable());

        $seller = $invoice->getSellerSnapshot();
        self::assertSame(['Acme SARL', '10 rue de Marseille', 'Tunis', 'TND'], [$seller?->name, $seller?->address->line1, $seller?->address->city, $seller?->currency]);
    }

    public function testAnInvoiceIsIssuedWithAtLeastOneLineAndADraftHasNoFixedFigures(): void
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [], [], $this->now);
        self::assertSame([null, null, null, null], [$invoice->getIssuedFigures(), $invoice->getDueDate(), $invoice->getCustomerSnapshot(), $invoice->getLanguage()]);

        $this->assertRefused('lines', fn () => $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), static fn (Invoice $i) => throw new \LogicException('never asked'), $this->now));
        self::assertSame([InvoiceStatus::Draft, null], [$invoice->getStatus(), $invoice->getNumber()]);
    }

    public function testAnInvoiceIsIssuedOnlyWithANameForEachOfItsUnitsAndARefusalLeavesTheDraftAsItWas(): void
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);

        try {
            $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), PrintedNames::in('fr', [], [])), static fn (Invoice $i) => throw new \RuntimeException('figures are asked only once the names are known'), $this->now);
            self::fail('an invoice whose kept names miss a unit is not issued');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('keeps no name for its unit', $refused->getMessage());
        }
        self::assertSame([InvoiceStatus::Draft, null, null, null, null], [$invoice->getStatus(), $invoice->getNumber(), $invoice->getIssuedFigures(), $invoice->getCustomerSnapshot(), $invoice->getPrintedNames()]);
    }

    public function testIssuedFiguresHoldOneRowPerLineAndTheirAmountsAtTheCurrencyScale(): void
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine(), $this->pieceLine()], [], $this->now);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Figures for 1 lines were given to an invoice of 2.');
        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(), $this->now);
    }

    public function testAPaymentLowersWhatIsDueAndTheStatusFollowsWhatIsPaidBothWays(): void
    {
        $invoice = $this->issued(total: '1190.000', withheld: '11.900', due: '1178.100');
        $today = new \DateTimeImmutable('2026-09-20');
        $recordedBy = Uuid::v7();

        $first = $invoice->recordPayment(new PaymentDetails(new \DateTimeImmutable('2026-09-15 22:00:00'), '178.1', PaymentMethod::Transfer, ' VIR-1 ', ''), $today, 3, $recordedBy, $this->now);

        self::assertSame(['2026-09-15', '178.100', PaymentMethod::Transfer, 'VIR-1', null], [$first->getDate()->format('Y-m-d'), $first->getAmount(), $first->getMethod(), $first->getReference(), $first->getNotes()]);
        self::assertTrue($recordedBy->equals($first->getRecordedBy()));
        self::assertSame([InvoiceStatus::PartiallyPaid, '178.100', '1000.000', '0.000'], $this->settlement($invoice), 'the issue day is a payment day');

        $second = $invoice->recordPayment(new PaymentDetails($today, '1000', PaymentMethod::Cash), $today, 3, null, $this->now);
        self::assertSame([InvoiceStatus::Paid, '1178.100', '0.000', '0.000'], $this->settlement($invoice), 'paying exactly what is due, today, pays the invoice');
        self::assertSame([$first, $second], $invoice->getPayments());
        self::assertSame('1190.000', $invoice->getIssuedFigures()?->total, 'a payment changes what is due, never what was invoiced');

        self::assertSame($first, $invoice->payment($first->getId()));
        $invoice->removePayment($first, $this->now);
        self::assertSame([InvoiceStatus::PartiallyPaid, '1000.000', '178.100', '0.000'], $this->settlement($invoice));
        $invoice->removePayment($second, $this->now);
        self::assertSame([InvoiceStatus::Issued, '0.000', '1178.100', '0.000'], $this->settlement($invoice), 'nothing paid is issued again');
        self::assertSame([[], null], [$invoice->getPayments(), $invoice->payment($first->getId())]);
    }

    public function testAPaymentIsAboveZeroAtMostWhatIsDueInTheCurrencyAndDatedFromTheIssueDayToToday(): void
    {
        $invoice = $this->issued(total: '1190.000', withheld: '11.900', due: '1178.100');
        $today = new \DateTimeImmutable('2026-09-20');
        $pay = fn (string $amount, string $day = '2026-09-18', int $scale = 3) => $invoice->recordPayment(new PaymentDetails(new \DateTimeImmutable($day), $amount, PaymentMethod::Check), $today, $scale, null, $this->now);

        foreach (['0', '0.000', '-5', '1.0001', '1,5', 'ten', ''] as $amount) {
            $this->assertRefused('amount', static fn () => $pay($amount), "amount \"$amount\"");
        }
        $this->assertRefused('amount', static fn () => $pay('1178.101'), 'a thousandth above what is due');
        $this->assertRefused('amount', static fn () => $pay('10.005', scale: 2), 'finer than a two-decimal currency');
        $this->assertRefused('date', static fn () => $pay('10', '2026-09-14'), 'the day before the issue day');
        $this->assertRefused('date', static fn () => $pay('10', '2026-09-21'), 'tomorrow');
        $this->assertRefused('reference', fn () => $invoice->recordPayment(new PaymentDetails($today, '1', PaymentMethod::Card, str_repeat('R', 65)), $today, 3, null, $this->now));
        $this->assertRefused('notes', fn () => $invoice->recordPayment(new PaymentDetails($today, '1', PaymentMethod::Other, null, str_repeat('n', 5001)), $today, 3, null, $this->now));
        self::assertSame([InvoiceStatus::Issued, '0.000', '1178.100', '0.000', []], [...$this->settlement($invoice), $invoice->getPayments()], 'a refused payment leaves no trace');

        $nothingDue = $this->issued(total: '0.000', withheld: '0.000', due: '0.000');
        self::assertSame(InvoiceStatus::Issued, $nothingDue->getStatus(), 'an invoice of nothing is issued, not paid: nothing was paid');
        $this->assertRefused('amount', fn () => $nothingDue->recordPayment(new PaymentDetails($today, '0.001', PaymentMethod::Cash), $today, 3, null, $this->now));
    }

    public function testOnlyAnIssuedInvoiceIsPaid(): void
    {
        $today = new \DateTimeImmutable('2026-09-20');
        $draft = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $cancelled = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $cancelled->cancel($this->now);

        foreach (['a draft' => $draft, 'a cancelled draft' => $cancelled] as $case => $invoice) {
            try {
                $invoice->recordPayment(new PaymentDetails($today, '1', PaymentMethod::Cash), $today, 3, null, $this->now);
                self::fail("$case was paid");
            } catch (InvoiceTransitionRefused) {
                self::assertSame([], $invoice->getPayments());
            }
        }
    }

    public function testACreditNoteCopiesAnIssuedInvoiceAndChargesTheTaxesItsInvoiceCharged(): void
    {
        [$vat, $vat13, $stamp] = [$this->tax('TVA19'), $this->tax('TVA13'), $this->tax('TIMBRE')];
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(new \DateTimeImmutable('2026-09-10'), 30, 'PO-77', 'Merci', 'VIP', '1', purchaseAttestation: new PurchaseAttestation('AT-9', new \DateTimeImmutable('2026-09-01'))), [
            new InvoiceLineDetails($this->product($this->company), 'Portable 14"', '2', $this->unit('C62'), '1250', '10', [$this->tax('FODEC'), $vat]),
        ], [$stamp, $this->tax('RS1')], $this->now);
        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(), $this->now);
        $vat->revise($vat->getName(), '7', null, null, false, $vat->isDefault(), true, null, $vat->getSortOrder(), 3, $this->now);

        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);

        self::assertSame([InvoiceType::CreditNote, InvoiceStatus::Draft, null, $invoice, $invoice->getCustomer(), $invoice->getEstablishment()], [$credit->getType(), $credit->getStatus(), $credit->getNumber(), $credit->getCorrectedInvoice(), $credit->getCustomer(), $credit->getEstablishment()]);
        // All but the document discount, which a credit note gives back in shares rather than takes as its own; the
        // purchase attestation too, as the note corrects a sale made under it.
        $header = $invoice->getHeader();
        self::assertNotNull($header->purchaseAttestation);
        self::assertEquals(new InvoiceHeader($header->supplyDate, $header->paymentTermsDays, $header->customerReference, $header->notesPrinted, $header->notesInternal, null, $header->operationCategory, purchaseAttestation: $header->purchaseAttestation), $credit->getHeader());
        // Each line as its invoice's, naming the invoice line it gives back.
        self::assertSame(\array_map(static fn ($line): array => array_replace($line->values(), [13 => $line->getId()->toRfc4122()]), $invoice->getLines()), \array_map(static fn ($line): array => $line->values(), $credit->getLines()));
        self::assertSame([['FODEC', '1.000'], ['TVA19', '19.000']], $this->rates($credit)[0], 'the VAT its invoice charged, not the rate changed since');
        self::assertSame(['TIMBRE', 'RS1'], \array_map(static fn (InvoiceTax $tax): string => $tax->getCode(), $credit->getDocumentTaxes()));
        self::assertNull($credit->getIssuedFigures());

        $credit->revise($credit->getEstablishment(), $credit->getCustomer(), $credit->getHeader(), [
            new InvoiceLineDetails(null, 'Portable 14"', '1', $this->unit('C62'), '1250', '10', [$this->tax('FODEC'), $vat]),
            new InvoiceLineDetails(null, 'Pose', '1', $this->unit('C62'), '40', null, [$vat13]),
        ], [$stamp], $this->now);
        $vat13->revise($vat13->getName(), '12', null, null, false, $vat13->isDefault(), true, null, $vat13->getSortOrder(), 3, $this->now);
        $stamp->revise($stamp->getName(), null, '2', null, false, $stamp->isDefault(), true, null, $stamp->getSortOrder(), 3, $this->now);
        $credit->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('AV-2026-00001', $this->now, 0, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($credit)), fn (Invoice $i) => $this->figures('-12.900', '0.000', '-12.900', lines: 2), $this->now);

        self::assertSame([[['FODEC', '1.000'], ['TVA19', '19.000']], [['TVA13', '12.000']]], $this->rates($credit), 'issuing charges what the invoice charged, and a tax it did not carry as it stands that day');
        self::assertSame([['TIMBRE', '1.000']], \array_map(static fn (InvoiceTax $tax): array => [$tax->getCode(), $tax->getAmount()], $credit->getDocumentTaxes()));
    }

    public function testIssuingFreezesTheCostOfEachLinesProductInItsOwnUnit(): void
    {
        $costed = Product::create($this->company, 'ART-002', new ProductDetails('Souris', null, ProductKind::Goods, '40', '22.5000'), $this->unit('C62'), null, [], $this->now);
        $uncosted = $this->product($this->company);
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [
            $this->pieceLine($costed),
            $this->pieceLine($costed, $this->unit('KGM')),
            $this->pieceLine($uncosted),
            $this->pieceLine(),
        ], [], $this->now);
        self::assertSame([null, null, null, null], \array_map(static fn ($line): ?string => $line->getUnitCost(), $invoice->getLines()), 'a draft freezes nothing');

        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(lines: 4), $this->now);
        $costed->revise('ART-002', new ProductDetails('Souris', null, ProductKind::Goods, '40', '30'), $this->unit('C62'), null, [], true, $this->now);

        self::assertSame(['22.5000', null, null, null], \array_map(static fn ($line): ?string => $line->getUnitCost(), $invoice->getLines()), 'the cost as it stood at issue, only in the product\'s own unit, which is the only one it is known in');

        // A credit note freezes the cost as it stands when IT is issued, not what its invoice froze (PROVISIONAL, § 7).
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);
        $credit->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('AV-2026-00001', $this->now, 0, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($credit)), fn (Invoice $i) => $this->figures('-12.900', '0.000', '-12.900', lines: 4), $this->now);
        self::assertSame(['30.0000', null, null, null], \array_map(static fn ($line): ?string => $line->getUnitCost(), $credit->getLines()));
    }

    public function testACreditNoteStatesItsReasonWhenItIsCreatedAndAnInvoiceHasNone(): void
    {
        $invoice = $this->issued('12.900', '0.000', '12.900');

        $credit = Invoice::creditNoteFor($invoice, "  Retour d'un portable défectueux  ", $this->now);

        self::assertSame("Retour d'un portable défectueux", $credit->getCreditNoteReason());
        self::assertNull($invoice->getCreditNoteReason());
        $this->assertRefused('creditNoteReason', fn () => Invoice::creditNoteFor($invoice, "  \n ", $this->now), 'a blank reason');
        $this->assertRefused('creditNoteReason', fn () => Invoice::creditNoteFor($invoice, str_repeat('é', Invoice::CREDIT_NOTE_REASON_MAX + 1), $this->now), 'a reason too long');
        self::assertSame(Invoice::CREDIT_NOTE_REASON_MAX, mb_strlen(Invoice::creditNoteFor($invoice, str_repeat('é', Invoice::CREDIT_NOTE_REASON_MAX), $this->now)->getCreditNoteReason() ?? ''), 'the longest reason is kept whole');
    }

    public function testOnlyAnIssuedInvoiceIsCreditedAndACreditNoteStaysWithItsCustomerAndIsNeverPaid(): void
    {
        $today = new \DateTimeImmutable('2026-09-20');
        $draft = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $invoice = $this->issued('12.900', '0.000', '12.900');
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);

        $this->assertRefused('customerId', fn () => $credit->revise($this->establishment(), $this->customer($this->company, 'CLI-0002'), new InvoiceHeader(), [$this->pieceLine()], [], $this->now));
        $credit->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('AV-2026-00001', $this->now, 0, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($credit)), fn (Invoice $i) => $this->figures('-12.900', '0.000', '-12.900'), $this->now);

        foreach ([
            'a draft credited' => fn () => Invoice::creditNoteFor($draft, 'Retour', $this->now),
            'a credit note credited' => fn () => Invoice::creditNoteFor($credit, 'Retour', $this->now),
            'a credit note paid' => fn () => $credit->recordPayment(new PaymentDetails($today, '1', PaymentMethod::Cash), $today, 3, null, $this->now),
        ] as $case => $attempt) {
            try {
                $attempt();
                self::fail("$case");
            } catch (InvoiceTransitionRefused) {
            }
        }
        self::assertSame([], $credit->getPayments());
    }

    /**
     * Every move a document's state refuses names why, for the screen to say it: a document never issued has no number,
     * so no reason about one names a reference, where the API's own English line could only show its id.
     */
    public function testEveryStateRefusalNamesItsReasonAndOnlyAnIssuedDocumentByItsNumber(): void
    {
        $today = new \DateTimeImmutable('2026-09-20');
        $draft = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $cancelled = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $cancelled->cancel($this->now);
        $issued = $this->issued('12.900', '0.000', '12.900');
        $credit = $this->issuedCreditNote($this->issued('12.900', '0.000', '12.900'), '-1.000');
        $deposit = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now, Uuid::v7(), deposit: true);
        $reference = ['reference' => 'FAC-2026-00001'];
        $pay = fn (Invoice $invoice) => $invoice->recordPayment(new PaymentDetails($today, '1', PaymentMethod::Cash), $today, 3, null, $this->now);

        foreach ([
            'a cancelled draft cancelled again' => [fn () => $cancelled->cancel($this->now), 'invoice_cancelled_already', []],
            'an issued invoice cancelled' => [fn () => $issued->cancel($this->now), 'invoice_not_cancellable', $reference],
            'a draft\'s receiver put right' => [fn () => $draft->correctReceiver(Receiver::named('Sami'), $this->now, null), 'invoice_receiver_as_drafted', []],
            'a cancelled draft\'s receiver put right' => [fn () => $cancelled->correctReceiver(Receiver::named('Sami'), $this->now, null), 'invoice_receiver_as_drafted', []],
            'a draft credited' => [fn () => Invoice::creditNoteFor($draft, 'Retour', $this->now), 'credit_note_of_draft', []],
            'a cancelled draft credited' => [fn () => Invoice::creditNoteFor($cancelled, 'Retour', $this->now), 'credit_note_of_draft', []],
            'a credit note credited' => [fn () => Invoice::creditNoteFor($credit, 'Retour', $this->now), 'credit_note_not_credited', []],
            'a credit note duplicated' => [fn () => Invoice::duplicateOf($credit, $this->now), 'credit_note_not_duplicated', []],
            'a deposit duplicated' => [fn () => Invoice::duplicateOf($deposit, $this->now), 'deposit_not_duplicated', []],
            'a draft paid' => [static fn () => $pay($draft), 'invoice_not_issued_paid', []],
            'a cancelled draft paid' => [static fn () => $pay($cancelled), 'invoice_not_issued_paid', []],
            'a credit note paid' => [static fn () => $pay($credit), 'credit_note_not_paid', []],
            'a draft paid beyond' => [static fn () => $draft->assertPaidBeyond($today), 'invoice_not_issued_paid', []],
            'a credit note paid beyond' => [static fn () => $credit->assertPaidBeyond($today), 'credit_note_not_paid', []],
            'an invoice paid beyond while due' => [static fn () => $issued->assertPaidBeyond($today), 'still_due', [...$reference, 'amount' => '12.900']],
        ] as $case => [$attempt, $reason, $params]) {
            try {
                $attempt();
                self::fail("accepted: $case");
            } catch (InvoiceTransitionRefused $refused) {
                self::assertSame([$reason, $params], [$refused->reason, $refused->params], $case);
            }
        }

        foreach ([
            'a cancelled draft revised' => [fn () => $cancelled->revise($this->establishment(), $cancelled->getCustomer(), new InvoiceHeader(), [], [], $this->now), 'invoice_draft_cancelled', []],
            'a cancelled draft issued' => [static fn () => $cancelled->assertDraft('is issued', issuing: true), 'invoice_draft_cancelled', []],
            'an issued invoice revised' => [fn () => $issued->revise($this->establishment(), $issued->getCustomer(), new InvoiceHeader(), [], [], $this->now), 'invoice_no_longer_draft', $reference],
            'an issued invoice issued again' => [static fn () => $issued->assertDraft('is issued', issuing: true), 'invoice_issued_already', $reference],
        ] as $case => [$attempt, $reason, $params]) {
            try {
                $attempt();
                self::fail("accepted: $case");
            } catch (InvoiceNotDraft $refused) {
                self::assertSame([$reason, $params], [$refused->reason, $refused->params], $case);
            }
        }
    }

    public function testACreditTakesItsAmountOffWhatItsInvoiceStillHasDueAtMostAllOfIt(): void
    {
        $invoice = $this->issued(total: '1190.000', withheld: '11.900', due: '1178.100');
        $today = new \DateTimeImmutable('2026-09-20');

        $invoice->credit($this->issuedCreditNote($invoice, '-178.100'), $this->now);

        self::assertSame([InvoiceStatus::PartiallyPaid, '0.000', '1000.000', '178.100'], $this->settlement($invoice), 'credited is no longer only issued');
        foreach ([
            'a draft credit note' => Invoice::creditNoteFor($invoice, 'Retour', $this->now),
            'another invoice\'s credit note' => $this->issuedCreditNote($this->issued('1190.000', '0.000', '1190.000'), '-0.001'),
            'an invoice' => $this->issued('0.001', '0.000', '0.001'),
        ] as $case => $wrong) {
            try {
                $invoice->credit($wrong, $this->now);
                self::fail("$case was credited");
            } catch (\LogicException $refused) {
                self::assertNotInstanceOf(InvalidInvoice::class, $refused, "$case is refused for what it is, not for its amount");
            }
        }
        self::assertSame([InvoiceStatus::PartiallyPaid, '0.000', '1000.000', '178.100'], $this->settlement($invoice));
        $payment = $invoice->recordPayment(new PaymentDetails($today, '1000', PaymentMethod::Transfer), $today, 3, null, $this->now);
        self::assertSame([InvoiceStatus::Paid, '1000.000', '0.000', '178.100'], $this->settlement($invoice));
        $invoice->removePayment($payment, $this->now);
        self::assertSame([InvoiceStatus::PartiallyPaid, '0.000', '1000.000', '178.100'], $this->settlement($invoice), 'deleting a payment keeps what was credited');

        $this->assertRefused('amountDue', fn () => $invoice->credit($this->issuedCreditNote($invoice, '-1000.001'), $this->now));
        self::assertSame([InvoiceStatus::PartiallyPaid, '0.000', '1000.000', '178.100'], $this->settlement($invoice));
        $invoice->credit($this->issuedCreditNote($invoice, '-1000.000'), $this->now);
        self::assertSame([InvoiceStatus::Paid, '0.000', '0.000', '1178.100'], $this->settlement($invoice), 'a credit up to what is due settles the invoice');
    }

    public function testAPaidInvoiceIsCreditedUpToWhatItInvoicedLessEarlierCreditsAndTheExcessBeyondWhatWasDueIsSaid(): void
    {
        $invoice = $this->issued(total: '1000.000', withheld: '0.000', due: '1000.000');
        $today = new \DateTimeImmutable('2026-09-20');
        $invoice->recordPayment(new PaymentDetails($today, '1000', PaymentMethod::Transfer), $today, 3, null, $this->now);
        self::assertSame([InvoiceStatus::Paid, '1000.000', '0.000', '0.000'], $this->settlement($invoice));

        self::assertSame('300.000', $invoice->creditExcess($this->issuedCreditNote($invoice, '-300.000')->getIssuedFigures() ?? throw new \LogicException('issued')), 'nothing is due, so all of it was paid');
        $this->assertRefused('amountDue', fn () => $invoice->credit($this->issuedCreditNote($invoice, '-1000.001'), $this->now));

        $invoice->credit($this->issuedCreditNote($invoice, '-300.000'), $this->now);
        self::assertSame([InvoiceStatus::Paid, '1000.000', '0.000', '300.000'], $this->settlement($invoice), 'what is due never goes below nothing');
        $this->assertRefused('amountDue', fn () => $invoice->credit($this->issuedCreditNote($invoice, '-700.001'), $this->now));
        $invoice->credit($this->issuedCreditNote($invoice, '-700.000'), $this->now);
        self::assertSame([InvoiceStatus::Paid, '1000.000', '0.000', '1000.000'], $this->settlement($invoice));

        $partly = $this->issued(total: '1000.000', withheld: '0.000', due: '1000.000');
        $partly->recordPayment(new PaymentDetails($today, '600', PaymentMethod::Transfer), $today, 3, null, $this->now);
        self::assertSame('0.000', $partly->creditExcess($this->issuedCreditNote($partly, '-400.000')->getIssuedFigures() ?? throw new \LogicException('issued')), 'what is still due takes the whole credit');
        self::assertSame('100.000', $partly->creditExcess($this->issuedCreditNote($partly, '-500.000')->getIssuedFigures() ?? throw new \LogicException('issued')), 'the part beyond the 400 still due was paid');
    }

    public function testALineKeepsTheDeliveryNoteLineItCameFromAndIssuingNamesThemButACreditNoteCopiesNone(): void
    {
        [$first, $second] = [Uuid::v7(), Uuid::v7()];
        $line = fn (?Uuid $from): InvoiceLineDetails => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [], $from);
        $this->assertRefused('lines[1].sourceDeliveryNoteLineId', fn () => Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($first), $line($first)], [], $this->now), 'a delivery note line invoiced twice');

        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($first), $line(null), $line($second)], [], $this->now);

        self::assertEquals([$first, null, $second], \array_map(static fn ($kept): ?Uuid => $kept->getSourceDeliveryNoteLineId(), $invoice->getLines()));
        self::assertSame(['lines'], $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [$line($second), $line(null), $line($first)], [], $this->now), 'where a line came from is part of what it says');
        self::assertSame([], $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [$line($second), $line(null), $line($first)], [], $this->now));
        $this->assertRefused('lines[2].sourceDeliveryNoteLineId', fn () => $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [$line($second), $line(null), $line($second)], [], $this->now));

        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(lines: 3), $this->now);

        $events = $invoice->releaseEvents();
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $events[0]);
        self::assertEquals([$second, $first], $events[0]->sourceDeliveryNoteLineIds, 'the delivery note lines its lines came from, in order');
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);
        self::assertSame([null, null, null], \array_map(static fn ($copied): ?Uuid => $copied->getSourceDeliveryNoteLineId(), $credit->getLines()), 'a credit note invoices no delivery note');
    }

    public function testALineNamesTheLotOrSerialSoldOnlyForAProductTrackedByOneAndACreditNoteKeepsIt(): void
    {
        // docs/SPEC.md § 7, 2026-09-24 12:40 row 5: invoice lines carry an optional lot or serial.
        $lotted = $this->product($this->company);
        $lotted->track(ProductTracking::Lot, $this->now);
        $untracked = Product::create($this->company, 'ART-002', new ProductDetails('Pose', null, ProductKind::Service, '40'), $this->unit('C62'), null, [], $this->now);
        $line = fn (?Product $product, ?string $lot): InvoiceLineDetails => new InvoiceLineDetails($product, 'Pièce', '1', $this->unit('C62'), '10', null, [], null, $lot);

        self::assertSame('L-12', $line($lotted, '  L-12 ')->lotCode, 'kept as typed, trimmed');
        self::assertNull($line($lotted, '  ')->lotCode, 'a blank lot names none');
        self::assertNull($line($untracked, null)->lotCode);
        $this->assertRefused('lotCode', static fn () => $line($untracked, 'L-12'), 'an untracked product');
        $this->assertRefused('lotCode', static fn () => $line(null, 'L-12'), 'a line with no product');
        $this->assertRefused('lotCode', static fn () => $line($lotted, 'L 12'), 'a space');
        $this->assertRefused('lotCode', static fn () => $line($lotted, str_repeat('A', LotCode::MAX + 1)), 'too long');

        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($lotted, 'L-12'), $line($lotted, null)], [], $this->now);
        self::assertSame(['L-12', null], \array_map(static fn ($kept): ?string => $kept->getLotCode(), $invoice->getLines()));
        self::assertSame(['lines'], $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [$line($lotted, 'L-13'), $line($lotted, null)], [], $this->now), 'the lot is part of what a line says');
        self::assertSame([null, null], \array_map(static fn ($copied): ?string => $copied->getLotCode(), Invoice::duplicateOf($invoice, $this->now)->getLines()), 'a duplicate is a new sale, of pieces not chosen yet');

        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(lines: 2), $this->now);
        self::assertSame(['L-13', null], \array_map(static fn ($copied): ?string => $copied->getLotCode(), Invoice::creditNoteFor($invoice, 'Retour', $this->now)->getLines()), 'a credit note corrects the goods its invoice named');
    }

    public function testASerialNumberIsNamedOnceOnADocument(): void
    {
        // A serial is one piece: named on two lines, it would be sold twice and found missing only at issue.
        $serialled = $this->product($this->company);
        $serialled->track(ProductTracking::Serial, $this->now);
        $other = Product::create($this->company, 'ART-002', new ProductDetails('Écran', null, ProductKind::Goods, '90'), $this->unit('C62'), null, [], $this->now);
        $other->track(ProductTracking::Serial, $this->now);
        $lotted = Product::create($this->company, 'ART-003', new ProductDetails('Colle', null, ProductKind::Goods, '5'), $this->unit('C62'), null, [], $this->now);
        $lotted->track(ProductTracking::Lot, $this->now);
        $line = fn (Product $product, ?string $code): InvoiceLineDetails => new InvoiceLineDetails($product, 'Pièce', '1', $this->unit('C62'), '10', null, [], null, $code);
        $create = fn (InvoiceLineDetails ...$lines): Invoice => Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), array_values($lines), [], $this->now);

        $this->assertRefusedFor('lines[2].lotCode', 'serial_named_once', static fn () => $create($line($serialled, 'SN-1'), $line($serialled, 'SN-2'), $line($serialled, 'SN-1')));
        $invoice = $create($line($serialled, 'SN-1'), $line($other, 'SN-1'), $line($lotted, 'L-1'), $line($lotted, 'L-1'), $line($serialled, null), $line($serialled, null));
        self::assertCount(6, $invoice->getLines(), 'another product\'s serial, a lot on two lines and lines naming none are kept');
        $this->assertRefusedFor('lines[1].lotCode', 'serial_named_once', fn () => $invoice->revise($invoice->getEstablishment(), $invoice->getCustomer(), new InvoiceHeader(), [$line($serialled, 'SN-1'), $line($serialled, 'SN-1')], [], $this->now), 'a revision too');
    }

    public function testIssuingNamesTheProductLinesDrawnByHandAndNeverThoseOfADeliveryNoteOrOfACreditNote(): void
    {
        $goods = $this->product($this->company);
        $lotted = Product::create($this->company, 'ART-003', new ProductDetails('Lot', null, ProductKind::Goods, '10'), $this->unit('C62'), null, [], $this->now);
        $lotted->track(ProductTracking::Lot, $this->now);
        $service = Product::create($this->company, 'ART-002', new ProductDetails('Pose', null, ProductKind::Service, '40'), $this->unit('C62'), null, [], $this->now);
        $line = fn (?Product $product, ?string $lot = null, ?Uuid $from = null): InvoiceLineDetails => new InvoiceLineDetails($product, 'Pièce', '2', $this->unit('C62'), '10', null, [], $from, $lot);
        $issue = new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), PrintedNames::in('fr', [$this->unit('C62')], []));

        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($goods, null, Uuid::v7()), $line($goods), $line($lotted, 'L-12'), $line(null), $line($service)], [], $this->now);
        $invoice->issue($issue, fn (Invoice $i) => $this->figures(lines: 5), $this->now);

        $event = $invoice->releaseEvents()[0];
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $event);
        self::assertEquals(
            [[$goods->getId(), '2.000', null], [$lotted->getId(), '2.000', 'L-12'], [$service->getId(), '2.000', null]],
            \array_map(static fn (\App\Module\Invoices\Domain\ValueObject\InvoicedQuantity $each): array => [$each->productId, $each->quantity, $each->lotCode], $event->directLines),
            'a line from a delivery note, and a line with no product, name no stock to move',
        );

        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);
        $credit->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('AV-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($credit)), fn (Invoice $i) => $this->figures(lines: 5), $this->now);
        $returned = $credit->releaseEvents()[0];
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $returned);
        self::assertSame([], $returned->directLines, 'a credit note takes nothing out');
    }

    public function testADepositNamingAProductNamesNoStockToMoveAndItsCreditNoteStartsReturningNothing(): void
    {
        $goods = $this->product($this->company);
        $deposit = $this->issuedWith(Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine($goods)], [], $this->now, deposit: true));

        $event = $deposit->releaseEvents()[0];
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $event);
        self::assertSame([], $event->directLines, 'a deposit\'s goods leave with the final invoice');
        self::assertSame([false], \array_map(static fn ($line): bool => $line->isReturned(), Invoice::creditNoteFor($deposit, 'Annulé', $this->now, goodsReturned: true)->getLines()), 'nothing left, so nothing starts as coming back');
    }

    public function testACreditNoteLineSaysWhetherItsGoodsCameBackAndIssuingNamesThemWithTheInvoiceTheyLeftWith(): void
    {
        $goods = $this->product($this->company);
        $other = Product::create($this->company, 'ART-004', new ProductDetails('Souris', null, ProductKind::Goods, '10'), $this->unit('C62'), null, [], $this->now);
        $line = fn (?Product $product, bool $returned = false): InvoiceLineDetails => new InvoiceLineDetails($product, 'Pièce', '2', $this->unit('C62'), '10', null, [], null, null, $returned);
        $issue = fn (string $number): \App\Module\Invoices\Domain\ValueObject\InvoiceIssue => new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue($number, new \DateTimeImmutable('2026-09-15'), 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), PrintedNames::in('fr', [$this->unit('C62')], []));

        $this->assertRefused('lines[0].returned', fn () => Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($goods, true)], [], $this->now), 'an invoice returns nothing');
        $this->assertRefused('returned', static fn () => $line(null, true), 'a line with no product has no goods to return');

        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$line($goods), $line($other), $line(null)], [], $this->now);
        $invoice->issue($issue('FAC-2026-00001'), fn (Invoice $i) => $this->figures(lines: 3), $this->now);
        $invoice->releaseEvents();

        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);
        self::assertSame([false, false, false], \array_map(static fn ($copied): bool => $copied->isReturned(), $credit->getLines()), 'nothing comes back until a person says so');
        $marked = [$line($goods, true), $line($other), $line(null)];
        self::assertSame(['lines'], $credit->revise($credit->getEstablishment(), $credit->getCustomer(), $credit->getHeader(), $marked, [], $this->now), 'whether the goods came back is part of what a line says');
        self::assertSame([], $credit->revise($credit->getEstablishment(), $credit->getCustomer(), $credit->getHeader(), $marked, [], $this->now));
        self::assertSame([true, false, false], \array_map(static fn ($kept): bool => $kept->isReturned(), $credit->getLines()));

        $credit->issue($issue('AV-2026-00001'), fn (Invoice $i) => $this->figures(lines: 3), $this->now);
        $event = $credit->releaseEvents()[0];
        self::assertInstanceOf(\App\Module\Invoices\Domain\Event\InvoiceIssued::class, $event);
        self::assertEquals(
            [$invoice->getId(), [[$goods->getId(), '2.000', null]]],
            [$event->correctsInvoiceId, \array_map(static fn (\App\Module\Invoices\Domain\ValueObject\InvoicedQuantity $each): array => [$each->productId, $each->quantity, $each->lotCode], $event->returnedLines)],
        );
        self::assertSame([], $event->directLines);
    }

    public function testADraftGivesBackOnlyItsCustomersDepositsAndADepositTakesNoLinesAndGivesNoneBack(): void
    {
        $customer = $this->customer($this->company);
        $deposit = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now, deposit: true);
        $this->assertRefused('lines', fn () => $deposit->addLines([$this->pieceLine()], $this->now), 'a deposit invoice is a share of its quote alone');
        self::assertCount(1, $deposit->getLines());

        $theirs = Invoice::create($this->company, $this->establishment(), $this->customer($this->company, 'CLI-0002'), new InvoiceHeader(), [$this->pieceLine()], [], $this->now, deposit: true);
        $draft = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $givingBack = fn (Invoice $of): InvoiceLineDetails => new InvoiceLineDetails(null, 'Acompte', '1', $this->unit('C62'), '10', null, [], deduction: new Deduction($of, []));
        $this->assertRefused('lines[0].deductsInvoiceId', fn () => $draft->addLines([$givingBack($theirs)], $this->now), "another customer's deposit, as a new draft refuses it");
        self::assertCount(1, $draft->getLines(), 'and nothing is added');
        foreach (['a draft, which has no number to be named by' => [$draft, 'chosen_not_a_deposit', []], 'an issued invoice' => [$issued = $this->issued('12.900', '0.000', '12.900'), 'not_a_deposit', ['reference' => $issued->getNumber()]]] as $case => [$chosen, $reason, $params]) {
            try {
                new Deduction($chosen, []);
                self::fail("$case was given back as a deposit");
            } catch (InvalidInvoice $refused) {
                self::assertSame(['deductsInvoiceId', $reason, $params], [$refused->field, $refused->reason, $refused->params], $case);
            }
        }

        $draft->addLines([$givingBack($deposit)], $this->now);
        self::assertSame([null, $deposit], \array_map(static fn ($line): ?Invoice => $line->getDeduction()?->deposit, $draft->getLines()));

        // A second deposit giving the first back would take it from the final invoice, which alone gives deposits back.
        $second = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now, deposit: true);
        try {
            $second->revise($second->getEstablishment(), $second->getCustomer(), $second->getHeader(), [$this->pieceLine(), $givingBack($deposit)], [], $this->now);
            self::fail('a deposit invoice gave another deposit back');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines[1].deductsInvoiceId', 'deposit_gives_no_deposit'], [$refused->field, $refused->reason]);
        }
        self::assertCount(1, $second->getLines());
    }

    public function testWhoReceivedTheGoodsIsNamedOnADraftHandingGoodsOfItsOwnAndKeptAsCopied(): void
    {
        $contactId = Uuid::v7();
        $ahmed = Receiver::named(' Ahmed Ben Salah ', $contactId);
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(receivedBy: $ahmed), [$this->pieceLine($this->product($this->company))], [], $this->now);

        self::assertTrue($invoice->getHeader()->receivedBy?->equals(Receiver::named('Ahmed Ben Salah', $contactId)));
        self::assertCount(1, $invoice->goodsOfItsOwn());
        $lines = $invoice->getLines();
        $same = [new InvoiceLineDetails($lines[0]->getProduct(), 'Pièce', '1', $lines[0]->getUnit(), '10', null, [])];
        self::assertSame([], $invoice->revise($this->establishment(), $invoice->getCustomer(), new InvoiceHeader(receivedBy: $ahmed), $same, [], $this->now), 'the same receiver is no change');
        self::assertSame(['receivedBy'], $invoice->revise($this->establishment(), $invoice->getCustomer(), new InvoiceHeader(receivedBy: Receiver::named('Sami')), $same, [], $this->now));
        self::assertSame(['Sami', null], [$invoice->getHeader()->receivedBy->name, $invoice->getHeader()->receivedBy->contactId]);
        self::assertSame(['receivedBy'], new InvoiceHeader()->differencesFrom(new InvoiceHeader(receivedBy: $ahmed)));
        self::assertSame([], new InvoiceHeader(receivedBy: Receiver::named('Sami'))->differencesFrom(new InvoiceHeader(receivedBy: Receiver::named('Sami'))));
    }

    public function testADocumentHandingNoGoodsOfItsOwnNamesNobodyWhoReceivedThem(): void
    {
        $sami = Receiver::named('Sami');
        $customer = $this->customer($this->company);
        $this->assertRefusedFor('receivedBy', 'receiver_off', fn () => Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(receivedBy: $sami), [$this->pieceLine()], [], $this->now), 'a line of service');
        $this->assertRefusedFor('receivedBy', 'receiver_off', fn () => Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(receivedBy: $sami), [$this->pieceLine($this->product($this->company))], [], $this->now, deposit: true), 'a deposit');
        $draft = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(receivedBy: $sami), [$this->pieceLine($this->product($this->company))], [], $this->now);
        $this->assertRefusedFor('receivedBy', 'receiver_off', fn () => $draft->revise($this->establishment(), $customer, new InvoiceHeader(receivedBy: $sami), [$this->pieceLine()], [], $this->now), 'its goods taken off');
        $this->assertRefusedFor('receivedBy', 'receiver_off', fn () => $draft->previewOf($this->establishment(), $customer, new InvoiceHeader(receivedBy: $sami), [$this->pieceLine()], [], $this->now), 'previewed so');
        self::assertSame($sami->name, $draft->getHeader()->receivedBy?->name, 'a refused revision leaves the draft as it was');
        self::assertCount(1, $draft->getLines());
        self::assertSame([], Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now)->goodsOfItsOwn());
    }

    public function testTheRuleRefusesNobodyOnlyWhereTheInvoiceHandsGoodsAndAnyoneWhereItIsOff(): void
    {
        $customer = $this->customer($this->company);
        $goods = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine($this->product($this->company))], [], $this->now);
        $services = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $named = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(receivedBy: Receiver::named('Sami')), [$this->pieceLine($this->product($this->company))], [], $this->now);

        $this->assertRefusedFor('receivedBy', 'receiver_required', static fn () => $goods->assertReceiverRule(ReceiverRule::Required));
        $services->assertReceiverRule(ReceiverRule::Required);
        $named->assertReceiverRule(ReceiverRule::Required);
        $goods->assertReceiverRule(ReceiverRule::Off);
        $this->assertRefusedFor('receivedBy', 'receiver_off', static fn () => $named->assertReceiverRule(ReceiverRule::Off));
        $named->assertReceiverRule(ReceiverRule::Optional);
    }

    public function testAnIssuedInvoiceKeepsWhoReceivedAsItWasIssuedAndACopyNamesNobody(): void
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(receivedBy: Receiver::named('Sami')), [$this->pieceLine($this->product($this->company))], [], $this->now);
        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures(), $this->now);

        self::assertSame('Sami', $invoice->getHeader()->receivedBy?->name);
        $this->expectException(InvoiceNotDraft::class);
        try {
            self::assertNull(Invoice::duplicateOf($invoice, $this->now)->getHeader()->receivedBy, 'a copy is a new sale');
            self::assertNull(Invoice::creditNoteFor($invoice, 'Retour', $this->now)->getHeader()->receivedBy, 'a credit note hands nothing over');
        } finally {
            $invoice->revise($this->establishment(), $invoice->getCustomer(), new InvoiceHeader(receivedBy: Receiver::named('Someone else')), [$this->pieceLine($this->product($this->company))], [], $this->now);
        }
    }

    public function testWhoReceivedAnIssuedInvoicesGoodsIsPutRightWhileItsPrintKeepsTheNameItWasIssuedWith(): void
    {
        $customer = $this->customer($this->company);
        $goods = [$this->pieceLine($this->product($this->company))];
        $draft = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(receivedBy: Receiver::named('Mauvais 4821')), $goods, [], $this->now);
        $this->assertTransitionRefused(fn () => $draft->correctReceiver(Receiver::named('Sami'), $this->now, null), 'a draft names its receiver as it is revised');

        $invoice = $this->issuedWith($draft);
        self::assertSame('Mauvais 4821', $invoice->getPrintedReceiverName(), 'frozen as it is issued');
        $later = $this->now->modify('+1 hour');
        $sami = Receiver::named('Sami Trabelsi', Uuid::v7());

        $clerk = Uuid::v7();
        self::assertTrue($invoice->correctReceiver($sami, $later, $clerk));
        self::assertTrue($invoice->getHeader()->receivedBy?->equals($sami), 'the screen says the corrected name');
        self::assertSame('Mauvais 4821', $invoice->getPrintedReceiverName(), 'what it was issued naming stays');
        self::assertEquals($later, $invoice->getUpdatedAt());
        self::assertFalse($invoice->correctReceiver(Receiver::named('Sami Trabelsi', $sami->contactId), $this->now->modify('+2 hours'), null), 'the same receiver changes nothing');
        self::assertEquals($later, $invoice->getUpdatedAt());
        self::assertTrue($invoice->correctReceiver(null, $later, null), 'someone named by mistake is taken away');
        self::assertNull($invoice->getHeader()->receivedBy);
        self::assertFalse($invoice->correctReceiver(null, $later, null));
        self::assertSame([
            ['previous' => 'Mauvais 4821', 'previousContactId' => null, 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => $clerk->toRfc4122()],
            ['previous' => 'Sami Trabelsi', 'previousContactId' => $sami->contactId?->toRfc4122(), 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => null],
        ], $invoice->getReceiverCorrections(), 'every name a correction replaced is kept, with when and by whom; one changing nothing adds none');

        $invoice->recordPayment(new PaymentDetails(new \DateTimeImmutable('2026-09-15'), '12.900', PaymentMethod::Cash, null, null), new \DateTimeImmutable('2026-09-15'), 3, null, $this->now);
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        self::assertTrue($invoice->correctReceiver(Receiver::named('Sami'), $later, null), 'paid, it was still handed over');

        $cancelled = Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), $goods, [], $this->now);
        $cancelled->cancel($this->now);
        $this->assertTransitionRefused(static fn () => $cancelled->correctReceiver(Receiver::named('Sami'), $later, null), 'a cancelled draft hands nothing over');

        $services = $this->issuedWith(Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), [$this->pieceLine()], [], $this->now));
        $this->assertRefusedFor('receivedBy', 'receiver_off', static fn () => $services->correctReceiver(Receiver::named('Sami'), $later, null), 'an invoice of services');
        self::assertFalse($services->correctReceiver(null, $later, null), 'naming nobody on it changes nothing');
        $credit = $this->issuedCreditNote($invoice, '-12.900');
        $this->assertRefusedFor('receivedBy', 'receiver_off', static fn () => $credit->correctReceiver(Receiver::named('Sami'), $later, null), 'a credit note');
        self::assertNull($credit->getPrintedReceiverName());
        $deposit = $this->issuedWith(Invoice::create($this->company, $this->establishment(), $customer, new InvoiceHeader(), $goods, [], $this->now, deposit: true));
        $this->assertRefusedFor('receivedBy', 'receiver_off', static fn () => $deposit->correctReceiver(Receiver::named('Sami'), $later, null), 'a deposit');
    }

    private function issuedWith(Invoice $draft): Invoice
    {
        $draft->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', $this->now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($draft)), fn (Invoice $i) => $this->figures(), $this->now);

        return $draft;
    }

    /** @param \Closure(): mixed $attempt */
    private function assertTransitionRefused(\Closure $attempt, string $case): void
    {
        try {
            $attempt();
            self::fail("accepted: $case");
        } catch (InvoiceTransitionRefused $refused) {
            self::assertStringContainsString('draft', $refused->getMessage(), $case);
        }
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefusedFor(string $field, string $reason, \Closure $attempt, string $case = ''): void
    {
        try {
            $attempt();
            self::fail("$field accepted $case");
        } catch (InvalidInvoice $refused) {
            self::assertSame([$field, $reason], [$refused->field, $refused->reason], $case);
        }
    }

    private function issuedCreditNote(Invoice $invoice, string $due): Invoice
    {
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->now);
        $credit->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('AV-2026-00001', $this->now, 0, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($credit)), fn (Invoice $i) => $this->figures($due, '0.000', $due), $this->now);

        return $credit;
    }

    /** @return list<list<array{string, string}>> each line's taxes, code and rate */
    private function rates(Invoice $invoice): array
    {
        return \array_map(static fn ($line): array => \array_map(static fn ($tax): array => [$tax->getCode(), $tax->getRate()], $line->getTaxes()), $invoice->getLines());
    }

    private function issued(string $total, string $withheld, string $due): Invoice
    {
        $invoice = Invoice::create($this->company, $this->establishment(), $this->customer($this->company), new InvoiceHeader(), [$this->pieceLine()], [], $this->now);
        $invoice->issue(new \App\Module\Invoices\Domain\ValueObject\InvoiceIssue('FAC-2026-00001', new \DateTimeImmutable('2026-09-15 08:00:00'), 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $i) => $this->figures($total, $withheld, $due), $this->now);

        return $invoice;
    }

    /** @return array{InvoiceStatus, string, string, string} status, amount paid, amount due, amount credited */
    private function settlement(Invoice $invoice): array
    {
        $figures = $invoice->getIssuedFigures();
        self::assertNotNull($figures);

        return [$invoice->getStatus(), $figures->amountPaid, $figures->amountDue, $figures->amountCredited];
    }

    private function figures(string $total = '12.900', string $withheld = '0.000', string $due = '12.900', int $lines = 1): \App\Module\Invoices\Domain\ValueObject\InvoiceFigures
    {
        return new \App\Module\Invoices\Domain\ValueObject\InvoiceFigures(
            subtotalNet: '10.000',
            documentDiscount: '0.000',
            totalNet: '10.000',
            taxes: [['code' => 'TVA19', 'rate' => '19.000', 'base' => '10.000', 'amount' => '1.900']],
            totalTax: '1.900',
            fixedTaxes: [['code' => 'TIMBRE', 'amount' => '1.000']],
            total: $total,
            withholdings: '0.000' === $withheld ? [] : [['code' => 'RS1', 'rate' => '1.000', 'base' => $total, 'amount' => $withheld]],
            withholdingAmount: $withheld,
            amountDue: $due,
            lines: array_fill(0, $lines, ['net' => '10.000', 'tax' => '1.900', 'gross' => '11.900']),
        );
    }

    /** @param list<TaxComponent> $taxes */
    private function pieceLine(?Product $product = null, ?Unit $unit = null, array $taxes = []): InvoiceLineDetails
    {
        return new InvoiceLineDetails($product, 'Pièce', '1', $unit ?? $this->unit('C62'), '10', null, $taxes);
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefused(string $field, \Closure $attempt, string $case = ''): void
    {
        try {
            $attempt();
            self::fail("$field accepted $case");
        } catch (InvalidInvoice $refused) {
            self::assertSame($field, $refused->field, $case);
        }
    }

    private function establishment(): Establishment
    {
        return $this->establishments->ofCompany($this->company->getId())[0];
    }

    private function customer(Company $company, string $number = 'CLI-0001'): Customer
    {
        $regime = new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $this->now);

        return Customer::create($company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, $regime, [], $this->now);
    }

    private function product(Company $company): Product
    {
        return Product::create($company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250'), $this->unit('C62', $company), null, [], $this->now);
    }

    private function unit(string $code, ?Company $company = null): Unit
    {
        $unit = $this->units->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function tax(string $code, ?Company $company = null): TaxComponent
    {
        $tax = $this->taxes->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($tax);

        return $tax;
    }
}
