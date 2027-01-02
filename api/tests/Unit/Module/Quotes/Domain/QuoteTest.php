<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Quotes\Domain;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Quotes\Domain\Exception\InvalidQuote;
use App\Module\Quotes\Domain\Exception\QuoteNotDraft;
use App\Module\Quotes\Domain\Exception\QuoteTransitionRefused;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLineTax;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Module\Quotes\Domain\ValueObject\QuoteLineDetails;
use App\Module\Quotes\Domain\ValueObject\QuotePrint;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class QuoteTest extends TestCase
{
    private \DateTimeImmutable $now;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private Company $company;
    private Company $globex;
    private Customer $customer;

    protected function setUp(): void
    {
        $clock = new MockClock('2026-10-01 09:00:00');
        $this->now = $clock->now();
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), $clock);
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $provision->handle($this->company);
        $provision->handle($this->globex);
        $this->customer = $this->customer($this->company);
    }

    public function testADraftHoldsItsLinesInOrderWithTheirDiscountAndTheRatesItsTaxesHaveToday(): void
    {
        $product = $this->product($this->company);

        $quote = Quote::create($this->company, $this->establishment(), $this->customer, new QuoteHeader('RFQ-12', 'Livraison comprise.', 'Client pressé', '50'), [
            new QuoteLineDetails($product, 'Tour CNC, réglage', '3', $this->unit('C62'), '1250.5', '10', [$this->tax('FODEC'), $this->tax('TVA19')]),
            new QuoteLineDetails(null, 'Installation', '1.5', $this->unit('HUR'), '80', null, []),
        ], $this->now);

        self::assertSame(QuoteStatus::Draft, $quote->getStatus());
        self::assertNull($quote->getNumber());
        self::assertNull($quote->getValidUntil());
        self::assertSame(['RFQ-12', 'Livraison comprise.', 'Client pressé', '50.000'], [$quote->getHeader()->customerReference, $quote->getHeader()->notesPrinted, $quote->getHeader()->notesInternal, $quote->getHeader()->discountAmount]);
        [$first, $second] = $quote->getLines();
        self::assertSame([1, $product, '3.000', '1250.5000', '10.000'], [$first->getPosition(), $first->getProduct(), $first->getQuantity(), $first->getUnitPriceNet(), $first->getDiscountRate()]);
        self::assertSame(
            [['FODEC', '1.000', true], ['TVA19', '19.000', false]],
            \array_map(static fn (QuoteLineTax $tax): array => [$tax->getCode(), $tax->getRate(), $tax->entersVatBase()], $first->getTaxes()),
        );
        self::assertSame([2, null, '1.500', null], [$second->getPosition(), $second->getProduct(), $second->getQuantity(), $second->getDiscountRate()]);
    }

    public function testALineIsWrittenTheWayAnInvoiceLineIs(): void
    {
        $this->assertRefused('quantity', fn () => new QuoteLineDetails(null, 'X', '0', $this->unit('C62'), '1', null, []));
        $this->assertRefused('quantity', fn () => new QuoteLineDetails(null, 'X', '1.5', $this->unit('C62'), '1', null, []), 'a piece counts whole');
        $this->assertRefused('unitPriceNet', fn () => new QuoteLineDetails(null, 'X', '1', $this->unit('C62'), '-1', null, []));
        $this->assertRefused('discountRate', fn () => new QuoteLineDetails(null, 'X', '1', $this->unit('C62'), '1', '100.5', []));
        $this->assertRefused('description', fn () => new QuoteLineDetails(null, '  ', '1', $this->unit('C62'), '1', null, []));
        $this->assertRefused('taxComponentIds', fn () => new QuoteLineDetails(null, 'X', '1', $this->unit('C62'), '1', null, [$this->tax('TVA19'), $this->tax('TVA19')]));
        $this->assertRefused('taxComponentIds', fn () => new QuoteLineDetails(null, 'X', '1', $this->unit('C62'), '1', null, [$this->tax('TIMBRE')]), 'a document tax');
        $this->assertRefused('discountAmount', static fn () => new QuoteHeader(discountAmount: '1.2345'));
    }

    public function testEverythingAQuoteNamesIsItsOwnCompanys(): void
    {
        $this->assertRefused('customerId', fn () => Quote::create($this->company, $this->establishment(), $this->customer($this->globex), new QuoteHeader(), [], $this->now));
        $this->assertRefused('lines[0].unitId', fn () => Quote::create($this->company, $this->establishment(), $this->customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'X', '1', $this->unit('C62', $this->globex), '1', null, []),
        ], $this->now));
        $this->assertRefused('lines[0].productId', fn () => Quote::create($this->company, $this->establishment(), $this->customer, new QuoteHeader(), [
            new QuoteLineDetails($this->product($this->globex), 'X', '1', $this->unit('C62'), '1', null, []),
        ], $this->now));
    }

    public function testARevisionNamesWhatChangedAndOnlyADraftIsRevised(): void
    {
        $quote = $this->draft();

        self::assertSame([], $quote->revise($this->establishment(), $this->customer, new QuoteHeader(), [$this->line('10')], $this->now));
        self::assertSame(['customerReference', 'discountAmount', 'lines'], $quote->revise($this->establishment(), $this->customer, new QuoteHeader('RFQ-1', discountAmount: '1'), [$this->line('12')], $this->now));

        $this->send($quote);
        $this->expectException(QuoteNotDraft::class);
        $quote->revise($this->establishment(), $this->customer, new QuoteHeader(), [$this->line('13')], $this->now);
    }

    public function testSendingNumbersItFixesItsDaysAndKeepsWhatItSaysThatDay(): void
    {
        $quote = $this->draft();

        $quote->send('DEV-2026-10-00001', new \DateTimeImmutable('2026-10-01 23:30:00'), 30, new QuotePrint('fr', true, new PrintSettings('Merci', 'auto', 'auto')), KeptNames::of($quote), $this->now);

        self::assertSame(QuoteStatus::Sent, $quote->getStatus());
        self::assertSame('DEV-2026-10-00001', $quote->getNumber());
        self::assertSame(['2026-10-01', '2026-10-31'], [$quote->getIssueDate()?->format('Y-m-d'), $quote->getValidUntil()?->format('Y-m-d')]);
        self::assertSame('Carthage Conseil', $quote->getCustomerSnapshot()?->name);
        self::assertSame('Acme', $quote->getSellerSnapshot()?->name);
        self::assertSame(['fr', true, 'Merci'], [$quote->getPrintSettings()?->language, $quote->getPrintSettings()?->signatureBlock, $quote->getPrintSettings()?->print->printedNotes]);

        $this->expectException(QuoteNotDraft::class);
        $this->send($quote);
    }

    public function testAQuoteIsSentOnlyWithANameForEachOfItsUnitsAndARefusalLeavesTheDraftAsItWas(): void
    {
        $quote = $this->draft();

        try {
            $quote->send('DEV-2026-10-00001', $this->now, 30, $this->print(), PrintedNames::in('fr', [], []), $this->now);
            self::fail('a quote whose kept names miss a unit is not sent');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('keeps no name for its unit', $refused->getMessage());
        }
        self::assertSame([QuoteStatus::Draft, null, null, null, null], [$quote->getStatus(), $quote->getNumber(), $quote->getCustomerSnapshot(), $quote->getPrintSettings(), $quote->getPrintedNames()]);
    }

    public function testAQuoteIsSentWithALineAndAPriceThatBindsForADayAtLeast(): void
    {
        $empty = Quote::create($this->company, $this->establishment(), $this->customer, new QuoteHeader(), [], $this->now);
        $this->assertRefused('lines', fn () => $this->send($empty));
        $this->assertRefused('validityDays', fn () => ($draft = $this->draft())->send('DEV-1', $this->now, 0, $this->print(), KeptNames::of($draft), $this->now));
    }

    public function testItExpiresTheDayAfterItsValidityDateAndOnlyWhileItIsSent(): void
    {
        $draft = $this->draft();
        self::assertFalse($draft->isExpired(new \DateTimeImmutable('2027-01-01')), 'a draft has no date to pass');

        $quote = $this->draft();
        $quote->send('DEV-1', new \DateTimeImmutable('2026-10-01'), 30, $this->print(), KeptNames::of($quote), $this->now);
        self::assertFalse($quote->isExpired(new \DateTimeImmutable('2026-10-31 23:59:00')), 'the price holds on its last day');
        self::assertTrue($quote->isExpired(new \DateTimeImmutable('2026-11-01 00:00:00')));

        $quote->accept(new \DateTimeImmutable('2026-11-02'), new \DateTimeImmutable('2026-11-02'), $this->now, ReceiverRule::Optional);
        self::assertFalse($quote->isExpired(new \DateTimeImmutable('2026-11-03')), 'an answered quote no longer waits');
    }

    public function testASentQuoteIsAcceptedEvenExpiredOnADayFromItsIssueToToday(): void
    {
        $quote = $this->sent();
        $this->assertRefused('answeredOn', fn () => $quote->accept(new \DateTimeImmutable('2026-09-30'), new \DateTimeImmutable('2026-12-01'), $this->now, ReceiverRule::Optional), 'before its issue day');
        $this->assertRefused('answeredOn', fn () => $quote->accept(new \DateTimeImmutable('2026-12-02'), new \DateTimeImmutable('2026-12-01'), $this->now, ReceiverRule::Optional), 'after today');

        $quote->accept(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-01'), $this->now, ReceiverRule::Optional);

        self::assertSame([QuoteStatus::Accepted, '2026-12-01'], [$quote->getStatus(), $quote->getAnsweredOn()?->format('Y-m-d')]);
        $this->expectException(QuoteTransitionRefused::class);
        $quote->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional);
    }

    public function testARefusalKeepsWhyWhenTheCompanyWasTold(): void
    {
        $quote = $this->sent();
        $this->assertRefused('reason', fn () => $quote->refuse($this->now, str_repeat('x', Quote::REASON_MAX + 1), $this->now, $this->now, ReceiverRule::Optional));
        self::assertSame(QuoteStatus::Sent, $quote->getStatus(), 'a refused refusal changes nothing');

        $quote->refuse($this->now, '  Trop cher.  ', $this->now, $this->now, ReceiverRule::Optional);
        self::assertSame([QuoteStatus::Refused, 'Trop cher.'], [$quote->getStatus(), $quote->getRefusalReason()]);

        $silent = $this->sent();
        $silent->refuse($this->now, '   ', $this->now, $this->now, ReceiverRule::Optional);
        self::assertNull($silent->getRefusalReason());
    }

    public function testOnlyADraftOrAnUnansweredQuoteIsClassedAndOnlyASentQuoteIsAnswered(): void
    {
        $draft = $this->draft();
        try {
            $draft->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
            self::fail('a draft was accepted');
        } catch (QuoteTransitionRefused) {
        }
        $draft->cancel($this->now);
        self::assertSame(QuoteStatus::Cancelled, $draft->getStatus());

        $answered = $this->sent();
        $answered->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
        $this->expectException(QuoteNotDraft::class);
        $answered->cancel($this->now);
    }

    public function testOnlyAnAcceptedQuoteIsInvoiced(): void
    {
        $sent = $this->sent();
        try {
            $sent->markInvoiced(Uuid::v7(), $this->now);
            self::fail('a sent quote was invoiced');
        } catch (QuoteTransitionRefused) {
        }
        self::assertNull($sent->getInvoiceId());

        $sent->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
        $invoice = Uuid::v7();
        $sent->markInvoiced($invoice, $this->now);
        self::assertSame($invoice, $sent->getInvoiceId());

        $again = Uuid::v7();
        $sent->markInvoiced($again, $this->now);
        self::assertSame($again, $sent->getInvoiceId());
        self::assertEquals([$invoice, $again], $sent->getInvoiceIds(), 'every invoice it was given, the first one first');
    }

    public function testWhoAnsweredIsNamedAsTheRuleSaysAndARefusedAnswerChangesNothing(): void
    {
        $sami = Receiver::named('Sami Trabelsi');
        $quote = $this->sent();
        try {
            $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Required);
            self::fail('an answer naming nobody was taken where the customer\'s quotes require someone');
        } catch (InvalidQuote $refused) {
            self::assertSame(['receivedBy', 'receiver_required'], [$refused->field, $refused->reason]);
        }
        try {
            $quote->refuse($this->now, 'Trop cher.', $this->now, $this->now, ReceiverRule::Off, $sami);
            self::fail('someone was named where the customer\'s quotes name nobody');
        } catch (InvalidQuote $refused) {
            self::assertSame(['receivedBy', 'receiver_off'], [$refused->field, $refused->reason]);
        }
        self::assertSame([QuoteStatus::Sent, null, null, null], [$quote->getStatus(), $quote->getAnsweredOn(), $quote->getRefusalReason(), $quote->getReceivedBy()], 'a refused answer leaves the quote as it was');

        $ahmed = Receiver::named('Ahmed Ben Salah', Uuid::v7());
        $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Required, $ahmed);
        self::assertSame(QuoteStatus::Accepted, $quote->getStatus());
        self::assertEquals($ahmed, $quote->getReceivedBy());

        $refused = $this->sent();
        $refused->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional, $sami);
        self::assertEquals($sami, $refused->getReceivedBy());
        $nobody = $this->sent();
        $nobody->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional);
        self::assertNull($nobody->getReceivedBy(), 'optional: nobody named is nobody');
    }

    public function testWhoAnsweredIsPutRightOnlyOnceTheQuoteIsAnswered(): void
    {
        $sami = Receiver::named('Sami Trabelsi');
        $cancelled = $this->draft();
        $cancelled->cancel($this->now);
        foreach (['a draft' => $this->draft(), 'a sent quote' => $this->sent(), 'a cancelled quote' => $cancelled] as $case => $quote) {
            try {
                $quote->correctReceiver($sami, $this->now, null);
                self::fail("$case had who answered put right");
            } catch (QuoteTransitionRefused) {
                self::assertNull($quote->getReceivedBy(), $case);
            }
        }

        $quote = $this->sent();
        $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Optional, Receiver::named('Sami Trabelsy'));
        $later = new \DateTimeImmutable('2026-10-02 10:00:00');
        $clerk = Uuid::v7();
        self::assertTrue($quote->correctReceiver($sami, $later, $clerk));
        self::assertEquals([$sami, $later], [$quote->getReceivedBy(), $quote->getUpdatedAt()]);
        self::assertFalse($quote->correctReceiver(Receiver::named('Sami Trabelsi'), $this->now, null), 'the same name changes nothing');
        self::assertEquals($later, $quote->getUpdatedAt());
        self::assertTrue($quote->correctReceiver(null, $this->now, null), 'someone named by mistake');
        self::assertNull($quote->getReceivedBy());
        self::assertFalse($quote->correctReceiver(null, $this->now, null));
        self::assertSame([
            ['previous' => 'Sami Trabelsy', 'previousContactId' => null, 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => $clerk->toRfc4122()],
            ['previous' => 'Sami Trabelsi', 'previousContactId' => null, 'correctedAt' => $this->now->format(\DATE_ATOM), 'correctedBy' => null],
        ], $quote->getReceiverCorrections(), 'every name a correction replaced is kept, with when and by whom; one changing nothing adds none');

        $refused = $this->sent();
        $refused->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional);
        self::assertTrue($refused->correctReceiver($sami, $this->now, null), 'a refused quote is put right as an accepted one');
    }

    public function testAnAnswerTakenBackLeavesWhoGaveItInTheCorrections(): void
    {
        $quote = $this->sent();
        $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Optional, Receiver::named('Sami Trabelsi'));
        $later = new \DateTimeImmutable('2026-10-02 10:00:00');
        $clerk = Uuid::v7();
        $quote->takeAnswerBack($later, $clerk);
        self::assertSame([QuoteStatus::Sent, null, null], [$quote->getStatus(), $quote->getReceivedBy(), $quote->getAnsweredOn()]);
        self::assertSame([
            ['previous' => 'Sami Trabelsi', 'previousContactId' => null, 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => $clerk->toRfc4122()],
        ], $quote->getReceiverCorrections());

        $nobody = $this->sent();
        $nobody->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
        $nobody->takeAnswerBack($later, $clerk);
        self::assertSame([], $nobody->getReceiverCorrections(), 'nobody was named: there is no name to keep');
    }

    public function testEveryStateRefusalNamesItsReasonAndOnlyASentQuoteByItsNumber(): void
    {
        $draft = $this->draft();
        $cancelled = $this->draft();
        $cancelled->cancel($this->now);
        $sent = $this->sent();
        $accepted = $this->sent();
        $accepted->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
        $refused = $this->sent();
        $refused->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional);
        $reference = ['reference' => 'DEV-2026-10-00001'];
        $accept = fn (Quote $quote) => $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Optional);
        $refuse = fn (Quote $quote) => $quote->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional);

        foreach ([
            'a draft accepted' => [static fn () => $accept($draft), 'quote_not_sent', []],
            'a draft refused' => [static fn () => $refuse($draft), 'quote_not_sent', []],
            'an abandoned draft accepted' => [static fn () => $accept($cancelled), 'quote_draft_cancelled', []],
            'an accepted quote refused' => [static fn () => $refuse($accepted), 'quote_answered_already', $reference],
            'a refused quote accepted' => [static fn () => $accept($refused), 'quote_answered_already', $reference],
            'a draft\'s receiver put right' => [fn () => $draft->correctReceiver(Receiver::named('Sami'), $this->now, null), 'quote_not_answered', []],
            'a draft\'s answer taken back' => [fn () => $draft->takeAnswerBack($this->now, null), 'quote_not_answered', []],
            'a sent quote\'s answer taken back' => [fn () => $sent->takeAnswerBack($this->now, null), 'quote_not_answered', []],
            'a sent quote\'s receiver put right' => [fn () => $sent->correctReceiver(Receiver::named('Sami'), $this->now, null), 'quote_not_answered', []],
            'an abandoned draft\'s receiver put right' => [fn () => $cancelled->correctReceiver(Receiver::named('Sami'), $this->now, null), 'quote_draft_cancelled', []],
            'a draft invoiced' => [static fn () => $draft->assertInvoiceable(), 'quote_invoice_not_accepted', []],
            'a sent quote invoiced' => [static fn () => $sent->assertInvoiceable(), 'quote_invoice_not_accepted', []],
            'a refused quote invoiced' => [static fn () => $refused->assertInvoiceable(), 'quote_invoice_not_accepted', []],
            'an abandoned draft invoiced' => [static fn () => $cancelled->assertInvoiceable(), 'quote_draft_cancelled', []],
        ] as $case => [$attempt, $reason, $params]) {
            try {
                $attempt();
                self::fail("accepted: $case");
            } catch (QuoteTransitionRefused $refusal) {
                self::assertSame([$reason, $params], [$refusal->reason, $refusal->params], $case);
            }
        }

        foreach ([
            'an abandoned draft revised' => [fn () => $cancelled->revise($this->establishment(), $this->customer, new QuoteHeader(), [$this->line('10')], $this->now), 'quote_draft_cancelled', []],
            'an abandoned draft sent' => [fn () => $this->send($cancelled), 'quote_draft_cancelled', []],
            'an abandoned draft abandoned again' => [fn () => $cancelled->cancel($this->now), 'quote_draft_cancelled', []],
            'a sent quote revised' => [fn () => $sent->revise($this->establishment(), $this->customer, new QuoteHeader(), [$this->line('10')], $this->now), 'quote_no_longer_draft', $reference],
            'a sent quote sent again' => [fn () => $this->send($sent), 'quote_sent_already', $reference],
            'a sent quote sent again through the workflow\'s check' => [static fn () => $sent->assertDraft('is sent', sending: true), 'quote_sent_already', $reference],
            'an accepted quote abandoned' => [fn () => $accepted->cancel($this->now), 'quote_not_cancellable', $reference],
            'a refused quote abandoned' => [fn () => $refused->cancel($this->now), 'quote_not_cancellable', $reference],
        ] as $case => [$attempt, $reason, $params]) {
            try {
                $attempt();
                self::fail("accepted: $case");
            } catch (QuoteNotDraft $refusal) {
                self::assertSame([$reason, $params], [$refusal->reason, $refusal->params], $case);
            }
        }
    }

    /**
     * A quote sent and not answered is classed without follow-up as a validated delivery note or a sent order is
     * cancelled: its number stays given, never handed out again, and from then on it is refused everything by that number.
     */
    public function testASentQuoteClassedWithoutFollowUpKeepsItsNumberAndChangesNoMore(): void
    {
        $quote = $this->sent();
        $later = $this->now->modify('+1 hour');
        $quote->cancel($later);
        self::assertSame([QuoteStatus::Cancelled, 'DEV-2026-10-00001', $later], [$quote->getStatus(), $quote->getNumber(), $quote->getUpdatedAt()]);

        $reference = ['reference' => 'DEV-2026-10-00001'];
        foreach ([
            'revised' => [fn () => $quote->revise($this->establishment(), $this->customer, new QuoteHeader(), [$this->line('10')], $this->now), $reference],
            'sent again' => [fn () => $this->send($quote), $reference],
            'classed again' => [fn () => $quote->cancel($this->now), $reference],
            'accepted' => [fn () => $quote->accept($this->now, $this->now, $this->now, ReceiverRule::Optional), $reference],
            'refused' => [fn () => $quote->refuse($this->now, null, $this->now, $this->now, ReceiverRule::Optional), $reference],
            'invoiced' => [static fn () => $quote->assertInvoiceable(), $reference],
            'its receiver put right' => [fn () => $quote->correctReceiver(Receiver::named('Sami'), $this->now, null), $reference],
        ] as $case => [$attempt, $params]) {
            try {
                $attempt();
                self::fail("accepted: $case");
            } catch (QuoteNotDraft|QuoteTransitionRefused $refusal) {
                self::assertSame(['quote_cancelled', $params], [$refusal->reason, $refusal->params], $case);
            }
        }
    }

    private function draft(): Quote
    {
        return Quote::create($this->company, $this->establishment(), $this->customer, new QuoteHeader(), [$this->line('10')], $this->now);
    }

    private function sent(): Quote
    {
        $quote = $this->draft();
        $this->send($quote);

        return $quote;
    }

    private function send(Quote $quote): void
    {
        $quote->send('DEV-2026-10-00001', new \DateTimeImmutable('2026-10-01'), 30, $this->print(), KeptNames::of($quote), $this->now);
    }

    private function print(): QuotePrint
    {
        return new QuotePrint('fr', true, new PrintSettings('', 'auto', 'auto'));
    }

    private function line(string $price): QuoteLineDetails
    {
        return new QuoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), $price, null, []);
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefused(string $field, \Closure $attempt, string $case = ''): void
    {
        try {
            $attempt();
            self::fail("$field accepted $case");
        } catch (InvalidQuote $refused) {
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
        return Product::create($company, 'ART-001', new ProductDetails('Tour CNC', null, ProductKind::Goods, '1250'), $this->unit('C62', $company), null, [], $this->now);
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
