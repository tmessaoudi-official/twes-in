<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Application;

use App\Audit\Application\AuditEntry;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\ValueObject\ChargeLeftOut;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Application\Chain\SealInvoiceChains;
use App\Module\Invoices\Application\Credit\CreditAccountsHeld;
use App\Module\Invoices\Application\Credit\CreditAlerts;
use App\Module\Invoices\Application\Credit\TellCreditWatchers;
use App\Module\Invoices\Application\CreditNoteSettings;
use App\Module\Invoices\Application\DeliveryNoteRoom;
use App\Module\Invoices\Application\GoodsAlreadyOut;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Application\Print\InvoiceMentions;
use App\Module\Invoices\Application\Print\MentionDatumMissing;
use App\Module\Invoices\Application\Print\PartyIdentity;
use App\Module\Invoices\Application\Receiver\CorrectInvoiceReceiver;
use App\Module\Invoices\Application\Receiver\InvoiceReceiverSettings;
use App\Module\Invoices\Application\Statement\RunningAccount;
use App\Module\Invoices\Application\Statement\StatementSource;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Model\InvoiceLineTax;
use App\Module\Invoices\Domain\Model\InvoiceTax;
use App\Module\Invoices\Domain\ValueObject\Deduction;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Domain\ValueObject\OperationCategory;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\Notification;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Receivers\ChooseReceiver;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\DocumentWatermark;
use App\Shared\Domain\ValueObject\KeptLogo;
use App\Shared\Domain\ValueObject\KeptWording;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\WatermarkIntensity;
use App\Shared\Domain\ValueObject\WatermarkSpread;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Application\Numbering\AllocateNumber;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\AllowingSaleStock;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryCompanyLogos;
use App\Tests\Support\InMemoryCustomerCredits;
use App\Tests\Support\InMemoryDepositQuotes;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryInvoiceChains;
use App\Tests\Support\InMemoryInvoices;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryPrintedWordings;
use App\Tests\Support\InMemoryReceiverContacts;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemorySourceDeliveryNoteLines;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\RecordingDomainEvents;
use App\Tests\Support\ShippedDepositDeductions;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\ShippedMentionWording;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class InvoiceWorkflowTest extends TestCase
{
    /** A matricule fiscal of the shape the Tunisian preset expects, which issuing asks of a company and a business customer. */
    private const array MATRICULE = ['matricule_fiscal' => '1234567A/B/M/000'];

    private MockClock $clock;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private InMemoryNumberingSeries $series;
    private InMemoryInvoices $invoices;
    private InMemoryAuditTrail $audit;
    private FakeTransactions $transactions;
    private RecordingDomainEvents $events;
    private ChangeSettings $change;
    private ReadSetting $read;
    private InvoiceWorkflow $workflow;
    private InMemoryDepositQuotes $quotes;
    private Company $company;
    private Company $globex;
    private InMemoryCompanies $companies;

    protected function setUp(): void
    {
        // Half past eleven at night in UTC is already the 15th in Tunis: the company's day is the one that counts.
        $this->clock = new MockClock('2026-09-14 23:30:00', 'UTC');
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $this->series = new InMemoryNumberingSeries();
        $provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, $this->series, ShippedFiscalPresets::scales(), $this->clock);
        $provision->handle($this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));
        $provision->handle($this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));
        $this->invoices = new InMemoryInvoices();
        $this->transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($this->transactions);
        $this->events = new RecordingDomainEvents($this->transactions);
        $settings = new InMemorySettings();
        $catalog = new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new PresentationSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new InvoiceReceiverSettings(), new CreditNoteSettings()]);
        $resolve = new ResolveSettings($catalog, $settings);
        $this->read = new ReadSetting($resolve);
        $this->change = new ChangeSettings($catalog, $settings, $resolve, new InMemoryAuditTrail($settingTransactions = new FakeTransactions()), $this->clock, $settingTransactions, new RecordingDomainEvents(), new \App\Shared\Application\Phones\TypedPhones(new \App\Shared\Infrastructure\Intl\LibPhoneNumbers(new \Symfony\Component\Translation\IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Tests\Support\RecordingLiveChanges());
        $this->companies = InMemoryCompanies::holding($this->company, $this->globex);
        $numbers = new AllocateNumber($this->series, $this->transactions, $this->clock, new OpenBooks($this->companies));
        $this->workflow = new InvoiceWorkflow(
            $this->invoices,
            $numbers,
            $this->transactions,
            new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections()),
            new InvoiceMentions(ShippedFiscalPresets::presets(), new ExcludedTaxFamilies(ShippedFiscalPresets::presets()), ShippedMentionWording::wording(), new ReadSetting($resolve)),
            new ReadSetting($resolve),
            $this->events,
            $this->audit,
            $this->clock,
            new InMemoryCustomerCredits(),
            ShippedDepositDeductions::of($this->invoices, new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections())),
            new PartyIdentity(ShippedFiscalPresets::presets()),
            ShippedFiscalPresets::presets(),
            $this->quotes = new InMemoryDepositQuotes(),
            ShippedFiscalPresets::scales(),
            new SealInvoiceChains(new InMemoryInvoiceChains($this->invoices), $numbers, $this->transactions, self::createStub(PassFailures::class)),
            new DocumentNames($this->taxes),
            new ExcludedTaxFamilies(ShippedFiscalPresets::presets()),
            new DeliveryNoteRoom(new InMemorySourceDeliveryNoteLines(), $this->invoices),
            new AllowingSaleStock(),
            // No company here sets a credit limit: the watchers return before they read any account.
            new TellCreditWatchers(
                new RunningAccount(new class implements StatementSource {
                    public function balanceBefore(Uuid $companyId, Uuid $customerId, \DateTimeImmutable $day): string
                    {
                        throw new \LogicException('No credit limit is set, so no account is read.');
                    }

                    public function entries(Uuid $companyId, Uuid $customerId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
                    {
                        throw new \LogicException('No credit limit is set, so no account is read.');
                    }
                }, new InMemoryCustomerCredits(), $this->invoices, new ReadSetting($resolve), $this->clock, ShippedFiscalPresets::scales()),
                new InMemoryMemberships(),
                new class implements CreditAlerts {
                    public function onceCommitted(Notification ...$notifications): void
                    {
                        throw new \LogicException('No credit limit is set, so nobody is told.');
                    }
                },
                ShippedFiscalPresets::scales(),
                new class implements CreditAccountsHeld {
                    public function hold(Uuid $companyId, Uuid $keptCustomerId): void
                    {
                        throw new \LogicException('No credit limit is set, so no account is held.');
                    }
                },
            ),
            InMemoryCompanyLogos::make(),
            new InMemoryPrintedWordings(),
            new GoodsAlreadyOut($this->invoices),
        );
        foreach ([$this->company, $this->globex] as $company) {
            $company->reviseProfile(new CompanyProfile(legalName: $company->getName().' SARL', identifiers: self::MATRICULE, addressLine1: 'Rue de Marseille', city: 'Tunis'), new \DateTimeImmutable());
        }
    }

    public function testIssuingAnInvoiceOfGoodsAsksWhoReceivedThemWhereTheCustomersInvoicesMustSayBeforeTakingANumber(): void
    {
        $customer = $this->customer('standard', null);
        $atCustomer = new SettingContext($this->company, customerId: $customer->getId());
        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'required', null);
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId()) ?? throw new \LogicException('no unit');
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '10'), $unit, null, [], $this->clock->now());
        $goods = [new InvoiceLineDetails($product, 'Portable 14"', '1', $unit, '10', null, [])];

        $nobody = $this->draft($customer, lines: $goods);
        try {
            $this->workflow->issue($this->company, $nobody->getId(), null);
            self::fail('an invoice of goods was issued naming nobody where the customer\'s invoices must name someone');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['receivedBy', 'receiver_required'], [$refused->field, $refused->reason]);
        }
        self::assertSame([InvoiceStatus::Draft, null], [$nobody->getStatus(), $nobody->getNumber()]);

        self::assertSame('FAC-2026-09-00001', $this->workflow->issue($this->company, $this->draft($customer)->getId(), null)->getNumber(), 'a service hands nothing over, and the refusal took no number');
        $named = $this->workflow->issue($this->company, $this->draft($customer, new InvoiceHeader(receivedBy: Receiver::named('Sami')), $goods)->getId(), null);
        self::assertSame(['FAC-2026-09-00002', 'Sami'], [$named->getNumber(), $named->getHeader()->receivedBy?->name]);
        $last = array_last($this->audit->entries);
        self::assertNotNull($last);
        self::assertSame(['number' => 'FAC-2026-09-00002'], $last->changes, 'the journal names no one');

        $sami = $this->draft($customer, new InvoiceHeader(receivedBy: Receiver::named('Sami')), $goods);
        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'off', null);
        try {
            $this->workflow->issue($this->company, $sami->getId(), null);
            self::fail('a receiver was issued where the customer\'s invoices name nobody since the draft was saved');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['receivedBy', 'receiver_off'], [$refused->field, $refused->reason]);
        }
        self::assertSame('FAC-2026-09-00003', $this->workflow->issue($this->company, $nobody->getId(), null)->getNumber(), 'off, nobody is asked for');
    }

    public function testWhoReceivedAnIssuedInvoicesGoodsIsPutRightRecordingTheFieldNeverTheNameAndOnlyWhenItChanges(): void
    {
        $customer = $this->customer('standard', null);
        $atCustomer = new SettingContext($this->company, customerId: $customer->getId());
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId()) ?? throw new \LogicException('no unit');
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '10'), $unit, null, [], $this->clock->now());
        $goods = [new InvoiceLineDetails($product, 'Portable 14"', '1', $unit, '10', null, [])];
        $contacts = new InMemoryReceiverContacts();
        $sami = Uuid::v7();
        $contacts->contacts[$customer->getId()->toRfc4122()] = [$sami->toRfc4122() => 'Sami Trabelsi'];
        $correct = new CorrectInvoiceReceiver($this->invoices, $this->transactions, new ChooseReceiver($contacts), $this->read, $this->audit, $this->clock);
        $actor = Uuid::v7();
        $invoice = $this->workflow->issue($this->company, $this->draft($customer, new InvoiceHeader(receivedBy: Receiver::named('Mauvais 4821')), $goods)->getId(), null);
        $corrections = fn (): array => array_values(array_filter($this->audit->entries, static fn ($entry): bool => CorrectInvoiceReceiver::RECEIVER_CORRECTED === $entry->action));

        $this->clock->modify('+1 hour');
        self::assertSame($invoice, $correct->correct($this->company, $invoice->getId(), new ReceiverChoice($sami->toRfc4122()), $actor));
        self::assertEquals(Receiver::named('Sami Trabelsi', $sami), $invoice->getHeader()->receivedBy);
        self::assertSame('Mauvais 4821', $invoice->getPrintedReceiverName());
        self::assertSame([['Mauvais 4821', $actor->toRfc4122()]], \array_map(static fn (array $was): array => [$was['previous'], $was['correctedBy']], $invoice->getReceiverCorrections()), 'the name replaced is kept with whoever replaced it');
        $correct->correct($this->company, $invoice->getId(), new ReceiverChoice($sami->toRfc4122()), $actor);
        self::assertCount(1, $corrections(), 'sent again unchanged, nothing is recorded');
        $entry = $corrections()[0];
        self::assertEquals(['invoice', $invoice->getId(), $actor, ['fields' => ['receivedBy']], $this->company->getId()], [$entry->entityType, $entry->entityId, $entry->actorUserId, $entry->changes, $entry->companyId], 'the journal keeps the field, never the name');

        $correct->correct($this->company, $invoice->getId(), new ReceiverChoice(name: ' Leila Ben Ali ', addToContacts: true, mayAddContacts: true), $actor);
        self::assertEquals(Receiver::named('Leila Ben Ali', $invoice->getHeader()->receivedBy?->contactId), $invoice->getHeader()->receivedBy);
        self::assertSame([[$customer->getId()->toRfc4122(), 'Leila Ben Ali']], $contacts->added, 'added to the customer\'s contacts when asked');

        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'required', null);
        $this->assertReceiverRefused('receiver_required', fn () => $correct->correct($this->company, $invoice->getId(), null, $actor), 'nobody, where the customer\'s invoices must name someone');
        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'off', null);
        $this->assertReceiverRefused('receiver_off', fn () => $correct->correct($this->company, $invoice->getId(), new ReceiverChoice(name: 'Sami'), $actor), 'someone, where they name nobody');
        $correct->correct($this->company, $invoice->getId(), null, $actor);
        self::assertNull($invoice->getHeader()->receivedBy, 'switched off, the name given by mistake is taken back');
        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'optional', null);
        $theirs = Uuid::v7();
        $contacts->contacts[Uuid::v7()->toRfc4122()] = [$theirs->toRfc4122() => 'Someone Else'];
        $this->assertReceiverRefused('unknown_choice', fn () => $correct->correct($this->company, $invoice->getId(), new ReceiverChoice($theirs->toRfc4122()), $actor), 'another customer\'s contact');
        self::assertCount(3, $corrections(), 'a refusal records nothing');

        try {
            $correct->correct($this->company, $this->draft($customer, lines: $goods)->getId(), new ReceiverChoice(name: 'Sami'), $actor);
            self::fail('a draft was corrected');
        } catch (InvoiceTransitionRefused) {
        }
        $this->expectException(InvoiceNotFound::class);
        $correct->correct($this->globex, $invoice->getId(), new ReceiverChoice(name: 'Sami'), $actor);
    }

    /** @param \Closure(): mixed $attempt */
    private function assertReceiverRefused(string $reason, \Closure $attempt, string $case): void
    {
        try {
            $attempt();
            self::fail("accepted: $case");
        } catch (InvalidInvoice $refused) {
            self::assertSame(['receivedBy', $reason], [$refused->field, $refused->reason], $case);
        }
    }

    public function testIssuingNumbersTheInvoiceWithWhatItsCustomerAndCompanySayAndTellsInsideItsTransaction(): void
    {
        $customer = $this->customer('export', 'fiscal.mention.tn.export');
        $atCustomer = new SettingContext($this->company, customerId: $customer->getId());
        $this->change->change($atCustomer, 'document.language', SettingLevel::Customer, 'en', null);
        $this->change->change($atCustomer, 'document.payment_terms_days', SettingLevel::Customer, 60, null);
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: self::MATRICULE, addressLine1: 'Rue de Marseille', city: 'Tunis', invoiceFooterText: 'Merci de votre confiance', latePenaltyText: 'Pénalité de retard : 1 % par mois'), new \DateTimeImmutable());
        $invoice = $this->draft($customer);
        $actor = Uuid::v7();

        self::assertSame($invoice, $this->workflow->issue($this->company, $invoice->getId(), $actor));

        self::assertSame([InvoiceStatus::Issued, 'FAC-2026-09-00001', '2026-09-15', '2026-11-14', 60], [$invoice->getStatus(), $invoice->getNumber(), $invoice->getIssueDate()?->format('Y-m-d'), $invoice->getDueDate()?->format('Y-m-d'), $invoice->getHeader()->paymentTermsDays]);
        self::assertSame(['en', ['fiscal.mention.tn.export'], 'Pénalité de retard : 1 % par mois', 'Merci de votre confiance'], [$invoice->getLanguage(), $invoice->getMentionKeys(), $invoice->getLatePenaltyText(), $invoice->getFooter()]);
        self::assertSame(['10.000', '1.000', '11.000', '11.000'], [$invoice->getIssuedFigures()?->totalNet, $invoice->getIssuedFigures()?->fixedTaxes[0]['amount'], $invoice->getIssuedFigures()?->total, $invoice->getIssuedFigures()?->amountDue], 'an export customer pays no VAT, only the stamp');
        self::assertTrue($actor->equals($invoice->getIssuedBy()));
        self::assertSame(1, $this->transactions->committed);
        $entry = $this->audit->entries[0];
        self::assertSame(
            ['invoice', $invoice->getId(), 'invoice.issued', $actor, ['number' => 'FAC-2026-09-00001'], $this->company->getId()],
            [$entry->entityType, $entry->entityId, $entry->action, $entry->actorUserId, $entry->changes, $entry->companyId],
        );
        self::assertCount(1, $this->events->published);
        $event = $this->events->published[0];
        self::assertInstanceOf(InvoiceIssued::class, $event);
        self::assertSame([$invoice->getId(), InvoiceType::Invoice, 'FAC-2026-09-00001', '2026-09-15'], [$event->invoiceId, $event->type, $event->number, $event->issueDate->format('Y-m-d')]);
        self::assertSame([true], $this->events->whileInTransaction, 'published inside the transaction, stored with the change (the outbox)');

        self::assertSame('FAC-2026-09-00002', $this->workflow->issue($this->company, $this->draft($customer)->getId(), null)->getNumber());
    }

    /** A re-render (the PDF first rendered after the renderer failed at issue) prints what issuing kept. */
    public function testIssuingKeepsTheNotesAndFormatsItsCustomerAndCompanySay(): void
    {
        $customer = $this->customer('standard', null);
        $this->change->change(new SettingContext($this->company, customerId: $customer->getId()), 'document.printed_notes', SettingLevel::Customer, 'Virement à 30 jours.', null);
        $this->change->change(new SettingContext($this->company), 'presentation.date-format', SettingLevel::Company, 'ymd', null);
        $this->change->change(new SettingContext($this->company), 'document.layout', SettingLevel::Company, 'modern', null);
        $this->change->change(new SettingContext($this->company), 'document.accent', SettingLevel::Company, '#1F6FEB', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_intensity', SettingLevel::Company, 'marked', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_copies', SettingLevel::Company, '6', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_spread', SettingLevel::Company, 'spread', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_turn', SettingLevel::Company, '45', null);

        $invoice = $this->workflow->issue($this->company, $this->draft($customer)->getId(), null);
        $this->change->change(new SettingContext($this->company), 'document.layout', SettingLevel::Company, 'compact', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_copies', SettingLevel::Company, '12', null);
        $this->change->change(new SettingContext($this->company), 'document.watermark_turn', SettingLevel::Company, '0', null);

        $watermark = new DocumentWatermark(WatermarkIntensity::Marked, 6, WatermarkSpread::Spread, 45);
        self::assertEquals(new PrintSettings('Virement à 30 jours.', 'ymd', 'auto', true, true, new DocumentDesign(DocumentLayout::Modern, '#1f6feb', watermark: $watermark, logo: new KeptLogo(null), wording: new KeptWording())), $invoice->getPrintSettings(), 'the words and how to pay are on by default, and the design is frozen with the rest, with no logo that day and every label as shipped');
    }

    /**
     * What a copy prints the units and taxes as is kept as the invoice is issued, in its own language, for every tax of
     * the company: a charge or a withholding the totals add is named from it as surely as a line's tax.
     */
    public function testIssuingKeepsTheNamesOfItsUnitsAndOfEveryTaxInTheDocumentsLanguage(): void
    {
        $customer = $this->customer('export', 'fiscal.mention.tn.export');
        $this->change->change(new SettingContext($this->company, customerId: $customer->getId()), 'document.language', SettingLevel::Customer, 'ar', null);
        $draft = $this->draft($customer);
        self::assertNull($draft->getPrintedNames(), 'a draft prints the names as they are');

        $invoice = $this->workflow->issue($this->company, $draft->getId(), null);

        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $taxes = [];
        foreach ($this->taxes->ofCompany($this->company->getId()) as $component) {
            $taxes[$component->getCode()] = $component->nameIn('ar');
        }
        self::assertSame(['C62' => $unit->nameIn('ar')], $invoice->getPrintedNames()?->units);
        self::assertSame($taxes, $invoice->getPrintedNames()->taxes);
        self::assertSame('معلوم الطابع الجبائي', $invoice->getPrintedNames()?->taxes['TIMBRE'] ?? null);
    }

    /**
     * A deposit draft is edited like any other: issued, it is held to what its quote nets less what the quote's issued
     * deposits charged, and a refusal takes no number. Another deposit still a draft charges nothing yet.
     */
    public function testADepositIsIssuedOnlyWithinWhatItsQuoteLeaves(): void
    {
        $customer = $this->customer('standard', null);
        $quoteId = Uuid::v7();
        $this->quotes->quote($this->company, $quoteId, '100.000');
        $first = $this->deposit($customer, $quoteId, '60');
        $draft = $this->deposit($customer, $quoteId, '90');
        $second = $this->deposit($customer, $quoteId, '40.001');

        self::assertSame('FAC-2026-09-00001', $this->workflow->issue($this->company, $first->getId(), null)->getNumber(), 'the draft of 90 charges nothing yet');
        try {
            $this->workflow->issue($this->company, $second->getId(), null);
            self::fail('a deposit beyond what its quote leaves was issued');
        } catch (InvalidInvoice $refused) {
            self::assertSame('deposit', $refused->field);
            self::assertStringContainsString('40.000', $refused->getMessage());
        }
        self::assertSame([InvoiceStatus::Draft, null], [$second->getStatus(), $second->getNumber()]);

        $fits = $this->deposit($customer, $quoteId, '40');
        self::assertSame('FAC-2026-09-00002', $this->workflow->issue($this->company, $fits->getId(), null)->getNumber(), 'the refusal took no number, and filling the quote issues');
        self::assertSame(InvoiceStatus::Draft, $draft->getStatus());

        // A quote of another company is not this deposit's.
        $foreign = Uuid::v7();
        $this->quotes->quote($this->globex, $foreign, '1000.000');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A deposit is drawn from a quote of its own company.');
        $this->workflow->issue($this->company, $this->deposit($customer, $foreign, '1')->getId(), null);
    }

    /** What a document still charges is its net less what its issued credit notes took back; whole once that is all of it. */
    public function testWhatIssuedCreditNotesTookBackIsNoLongerCharged(): void
    {
        $totals = new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections());
        $charged = static fn (Invoice $invoice): array => [Decimal::format($totals->netStillCharged($invoice), 3), $invoice->isCreditedWhole()];
        $invoice = $this->withholdingDraft(['505', '495.5']);
        self::assertSame(['1000.500', false], $charged($invoice), 'a draft, as it stands');
        $this->workflow->issue($this->company, $invoice->getId(), null);
        $first = $this->creditOf($invoice, 0);
        self::assertSame(['1000.500', false], $charged($invoice), 'a draft credit note takes nothing back');
        $this->workflow->issue($this->company, $first->getId(), null);
        self::assertSame(['495.500', false], $charged($invoice));
        $this->workflow->issue($this->company, $this->creditOf($invoice, 1)->getId(), null);
        self::assertSame(['0.000', true], $charged($invoice), 'its credit notes together took all of it');

        $cancelled = $this->withholdingDraft(['10']);
        $cancelled->cancel($this->clock->now());
        self::assertSame(['0.000', false], $charged($cancelled));
    }

    /**
     * An invoice giving a deposit back nets less than it sold: credit notes of parts of it may reach that net with the
     * deposit still taken off what is kept, so it is credited whole only once they carry the deposit too.
     */
    public function testAnInvoiceGivingADepositBackIsCreditedWholeOnlyWithItsDeposit(): void
    {
        $customer = $this->customer('standard', null);
        $quoteId = Uuid::v7();
        $this->quotes->quote($this->company, $quoteId, '200.000');
        $finalOf = function () use ($customer, $quoteId): array {
            $deposit = $this->workflow->issue($this->company, $this->deposit($customer, $quoteId, '60')->getId(), null);
            $sold = $deposit->getLines()[0];
            $taxes = \array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $sold->getTaxes());

            return [$deposit, $this->workflow->issue($this->company, $this->draft($customer, null, [
                new InvoiceLineDetails(null, 'Pièce', '1', $sold->getUnit(), '40', null, $taxes),
                new InvoiceLineDetails(null, 'Pièce', '1', $sold->getUnit(), '60', null, $taxes),
                new InvoiceLineDetails(null, 'Acompte', '1', $sold->getUnit(), '60', null, $taxes, deduction: new Deduction($deposit, ['TVA19' => '11.400'])),
            ])->getId(), null)];
        };

        [$deposit, $kept] = $finalOf();
        $this->workflow->issue($this->company, $this->creditOf($kept, 0)->getId(), null);
        self::assertSame(['40.000', '40.000'], [$kept->getIssuedFigures()?->totalNet, $kept->netCredited()]);
        self::assertSame([false, true], [$kept->isCreditedWhole(), $kept->stillGivesBack($deposit->getId())], 'the piece at 60 is kept, paid by the deposit');

        [$other, $annulled] = $finalOf();
        $credit = Invoice::creditNoteFor($annulled, 'Annulation', $this->clock->now());
        $this->invoices->save($credit);
        self::assertTrue($annulled->stillGivesBack($other->getId()), 'a draft credit note takes nothing back');
        $this->workflow->issue($this->company, $credit->getId(), null);
        self::assertSame([true, false], [$annulled->isCreditedWhole(), $annulled->stillGivesBack($other->getId())]);
        self::assertFalse($annulled->stillGivesBack($deposit->getId()), 'a deposit it never had');
    }

    /**
     * 60 of net and its 11.400 of VAT given back, against what is sold without VAT and a stamp of 1.000: 70.400 come to
     * exactly nothing, a millime less to less than nothing, and 59 are below the deposit's net alone.
     */
    #[TestWith(['59', false])]
    #[TestWith(['70.399', false])]
    #[TestWith(['70.400', true])]
    public function testAnInvoiceIsNeverIssuedBelowTheDepositsItGivesBack(string $sold, bool $issued): void
    {
        $customer = $this->customer('standard', null);
        $quoteId = Uuid::v7();
        $this->quotes->quote($this->company, $quoteId, '200.000');
        $deposit = $this->workflow->issue($this->company, $this->deposit($customer, $quoteId, '60')->getId(), null);
        $given = $deposit->getLines()[0];
        $final = $this->draft($customer, null, [
            new InvoiceLineDetails(null, 'Pièce', '1', $given->getUnit(), $sold, null, []),
            new InvoiceLineDetails(null, 'Acompte', '1', $given->getUnit(), '60', null, \array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $given->getTaxes()), deduction: new Deduction($deposit, ['TVA19' => '11.400'])),
        ]);

        try {
            $this->workflow->issue($this->company, $final->getId(), null);
            self::assertTrue($issued, 'refused');
            self::assertSame('0.000', $final->getIssuedFigures()?->amountDue);
        } catch (InvalidInvoice $refused) {
            self::assertFalse($issued, $refused->getMessage());
            self::assertSame(['lines[1].deductsInvoiceId', 'deposits_beyond_invoice', ['references' => $deposit->getNumber()], null], [$refused->field, $refused->reason, $refused->params, $final->getNumber()]);
        }
    }

    public function testIssuingACreditNoteNumbersItInItsOwnSeriesAndTakesItOffItsInvoiceInTheSameTransaction(): void
    {
        $invoice = $this->workflow->issue($this->company, $this->draft($this->customer('standard', null))->getId(), null);
        self::assertSame('12.900', $invoice->getIssuedFigures()?->amountDue);
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $this->invoices->save($credit);
        $actor = Uuid::v7();

        self::assertSame($credit, $this->workflow->issue($this->company, $credit->getId(), $actor));

        self::assertSame([InvoiceStatus::Issued, 'AV-2026-09-00001', '-12.900'], [$credit->getStatus(), $credit->getNumber(), $credit->getIssuedFigures()?->amountDue]);
        self::assertSame([InvoiceStatus::Paid, '12.900', '0.000'], [$invoice->getStatus(), $invoice->getIssuedFigures()->amountCredited, $invoice->getIssuedFigures()->amountDue]);
        self::assertSame(2, $this->transactions->committed);
        self::assertSame([
            ['invoice', $credit->getId(), 'invoice.issued', $actor, ['number' => 'AV-2026-09-00001'], $this->company->getId()],
            ['invoice', $invoice->getId(), 'invoice.credited', $actor, ['creditNoteId' => $credit->getId()->toRfc4122(), 'number' => 'AV-2026-09-00001', 'amount' => '12.900'], $this->company->getId()],
        ], \array_map(static fn (AuditEntry $entry): array => [$entry->entityType, $entry->entityId, $entry->action, $entry->actorUserId, $entry->changes, $entry->companyId], \array_slice($this->audit->entries, 1)));
        $event = $this->events->published[1];
        self::assertInstanceOf(InvoiceIssued::class, $event);
        self::assertSame([$credit->getId(), InvoiceType::CreditNote, 'AV-2026-09-00001'], [$event->invoiceId, $event->type, $event->number]);

        $again = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $this->invoices->save($again);
        try {
            $this->workflow->issue($this->company, $again->getId(), $actor);
            self::fail('a credit note above what its invoice still has due was issued');
        } catch (InvalidInvoice $refused) {
            self::assertSame('amountDue', $refused->field);
        }
        self::assertSame([InvoiceStatus::Draft, null, '12.900', 3, 2], [$again->getStatus(), $again->getNumber(), $invoice->getIssuedFigures()->amountCredited, \count($this->audit->entries), \count($this->events->published)]);
    }

    public function testACreditNoteOfAnInvoiceThatWithheldWithholdsAtItsRateWhateverItsOwnTotal(): void
    {
        // 1000 net, VAT 190: 1190 reaches the RS1 threshold, so 11.900 is withheld; the stamp adds 1.000 outside it.
        $invoice = $this->workflow->issue($this->company, $this->withholdingDraft(['500', '500'])->getId(), null);
        self::assertSame(['1191.000', '11.900', '1179.100'], [$invoice->getIssuedFigures()?->total, $invoice->getIssuedFigures()?->withholdingAmount, $invoice->getIssuedFigures()?->amountDue]);

        // 595 of its own is under the threshold; the credit note withholds because its invoice did.
        $first = $this->workflow->issue($this->company, $this->creditOf($invoice, 0)->getId(), null);
        // It completes nothing, so it keeps the stamp, which the credit note completing the invoice gives back once.
        self::assertSame([[['RS1', '-5.950']], '-589.050'], [\array_map(static fn (array $held): array => [$held['code'], $held['amount']], $first->getIssuedFigures()->withholdings ?? []), $first->getIssuedFigures()?->amountDue]);
        self::assertSame([InvoiceStatus::PartiallyPaid, '590.050'], [$invoice->getStatus(), $invoice->getIssuedFigures()?->amountDue]);

        $second = $this->workflow->issue($this->company, $this->creditOf($invoice, 1)->getId(), null);
        self::assertSame('-590.050', $second->getIssuedFigures()?->amountDue);
        self::assertSame([InvoiceStatus::Paid, '0.000'], [$invoice->getStatus(), $invoice->getIssuedFigures()?->amountDue], 'a credit note of every line closes the invoice');
    }

    public function testTheLastCreditNoteAbsorbsWhatTheOthersRoundedSoTwoHalvesCloseTheInvoice(): void
    {
        // 1010 net, VAT 191.900: 1 % of 1201.900 is 12.019, while each half of 600.950 comes to 6.0095 on its own.
        $invoice = $this->workflow->issue($this->company, $this->withholdingDraft(['505', '505'])->getId(), null);
        self::assertSame('1190.881', $invoice->getIssuedFigures()?->amountDue);

        // The first leaves part of the invoice's base uncredited, so it rounds its own share away, as any does, and keeps
        // the stamp, which the second gives back.
        $first = $this->workflow->issue($this->company, $this->creditOf($invoice, 0)->getId(), null);
        self::assertSame([[['RS1', '-6.010']], '-594.940'], [$this->held($first), $first->getIssuedFigures()?->amountDue]);

        // The second completes that base, so it withholds what is left of the invoice's 12.019, not 1 % of itself.
        $second = $this->workflow->issue($this->company, $this->creditOf($invoice, 1)->getId(), null);
        self::assertSame([[['RS1', '-6.009']], '-595.941'], [$this->held($second), $second->getIssuedFigures()?->amountDue]);

        self::assertSame([InvoiceStatus::Paid, '0.000', '1190.881'], [$invoice->getStatus(), $invoice->getIssuedFigures()->amountDue, $invoice->getIssuedFigures()->amountCredited], 'the credit notes of a withheld invoice add up to it exactly');
    }

    /**
     * What a document withheld, as code and amount.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function held(Invoice $document): array
    {
        return \array_map(static fn (array $each): array => [$each['code'], $each['amount']], $document->getIssuedFigures()->withholdings ?? []);
    }

    public function testACreditNoteOfAnInvoiceThatWithheldNothingWithholdsNothing(): void
    {
        $invoice = $this->workflow->issue($this->company, $this->withholdingDraft(['100'])->getId(), null);
        self::assertSame([], $invoice->getIssuedFigures()?->withholdings, '119 is under the threshold');

        // A credit note takes lines of its own: above the threshold alone, it still withholds as its invoice did, not at all.
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $line = $invoice->getLines()[0];
        $credit->revise($credit->getEstablishment(), $credit->getCustomer(), $credit->getHeader(), [
            new InvoiceLineDetails(null, 'Pièce', '1', $line->getUnit(), '2000', null, \array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes())),
        ], \array_map(static fn (InvoiceTax $tax): TaxComponent => $tax->getTaxComponent(), $credit->getDocumentTaxes()), $this->clock->now());

        $totals = new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections());
        self::assertSame([], $totals->of($credit)->withholdings);
        self::assertSame(['RS1' => ChargeLeftOut::NotCharged], $totals->chargesLeftOut($credit));
        self::assertSame(['RS1' => ChargeLeftOut::BelowThreshold], $totals->chargesLeftOut($this->withholdingDraft(['100'])));
        self::assertSame([], $totals->chargesLeftOut($this->withholdingDraft(['1000'])));
    }

    public function testACreditNoteOfAnInvoiceTypedTaxIncludedGivesItBackWholeToTheMillime(): void
    {
        $invoice = $this->typedTaxIncluded(['10', '0.013', '7.777'], '3.001');
        $this->workflow->issue($this->company, $invoice->getId(), null);
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $this->invoices->save($credit);

        $this->workflow->issue($this->company, $credit->getId(), null);

        $charged = $invoice->getIssuedFigures();
        $given = $credit->getIssuedFigures();
        self::assertNotNull($charged);
        self::assertNotNull($given);
        $negative = static fn (string $amount): string => Decimal::format(Decimal::of($amount)->mul(-1), 3);
        self::assertSame(TaxBasis::Inclusive, $credit->getTaxBasis());
        self::assertSame('14.789', Decimal::format(Decimal::of($charged->totalNet)->add(Decimal::of($charged->totalTax)), 3), 'what was typed, less the discount');
        self::assertSame(
            \array_map($negative, [$charged->totalNet, $charged->totalTax, $charged->documentDiscount, $charged->total]),
            [$given->totalNet, $given->totalTax, $given->documentDiscount, $given->total],
            'net, tax, discount and stamp alike',
        );
        self::assertSame(\array_map($negative, array_column($charged->lines, 'net')), array_column($given->lines, 'net'));
        self::assertSame([], $this->totals()->chargesLeftOut($credit));
    }

    public function testAnInvoiceTypedTaxIncludedIsNeverCreditedInPart(): void
    {
        $invoice = $this->typedTaxIncluded(['10', '20'], null);
        $this->workflow->issue($this->company, $invoice->getId(), null);
        $credit = $this->creditOf($invoice, 0);

        self::assertSame('-10.000', $this->totals()->of($credit)->total, 'a draft is still read, its stamp kept until the whole is given back');
        $this->assertCreditedInPart(fn () => $this->totals()->checked($credit));
        $this->assertCreditedInPart(fn () => $this->workflow->issue($this->company, $credit->getId(), null));

        // As many lines at another price are no more the invoice than fewer of them.
        $repriced = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $lines = $repriced->getLines();
        $repriced->revise($repriced->getEstablishment(), $repriced->getCustomer(), $repriced->getHeader(), \array_map(static fn (InvoiceLine $line, string $price): InvoiceLineDetails => new InvoiceLineDetails(null, $line->getDescription(), '1', $line->getUnit(), $price, null, \array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes()), creditedLineId: $line->getCreditedLineId()), $lines, ['9', '21']), [], $this->clock->now());
        $this->assertCreditedInPart(fn () => $this->totals()->checked($repriced));
    }

    private function assertCreditedInPart(\Closure $attempt): void
    {
        try {
            $attempt();
            self::fail('An invoice typed tax included was credited in part.');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines', 'credit_note_taxes_included_whole'], [$refused->field, $refused->reason]);
        }
    }

    /**
     * A draft of one piece at each price, typed with its VAT 19 % in, carrying the stamp.
     *
     * @param list<string> $prices
     */
    private function typedTaxIncluded(array $prices, ?string $discount): Invoice
    {
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        $vat = $this->taxes->ofCodeInCompany('TVA19', $this->company->getId());
        $stamp = $this->taxes->ofCodeInCompany('TIMBRE', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        self::assertNotNull($stamp);
        $lines = \array_map(static fn (string $price): InvoiceLineDetails => new InvoiceLineDetails(null, 'Pièce', '1', $unit, $price, null, [$vat]), $prices);
        $invoice = Invoice::create($this->company, $this->establishments->ofCompany($this->company->getId())[0], $this->customer('standard', null), new InvoiceHeader(discountAmount: $discount), $lines, [$stamp], $this->clock->now(), taxBasis: TaxBasis::Inclusive);
        $this->invoices->save($invoice);

        return $invoice;
    }

    private function totals(): InvoiceTotals
    {
        return new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections());
    }

    /**
     * A country whose rule keeps the stamp with the invoice says so on every credit note, the completing one included:
     * the reason comes from the preset, never from which note it is.
     */
    public function testACreditNoteSaysAStampTheCountryKeepsIsKept(): void
    {
        $invoice = $this->workflow->issue($this->company, $this->withholdingDraft(['1000'])->getId(), null);
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        self::assertSame([], new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections())->chargesLeftOut($credit), 'the whole invoice gives its stamp back');

        $presets = sys_get_temp_dir().'/fiscal-kept-'.bin2hex(random_bytes(4));
        mkdir($presets);
        try {
            foreach (glob(\dirname(__DIR__, 5).'/config/fiscal/*.yaml') ?: [] as $file) {
                $yaml = (string) file_get_contents($file);
                file_put_contents($presets.'/'.basename($file), 'TN.yaml' === basename($file) ? str_replace('stamp: given_back_once', 'stamp: kept', $yaml) : $yaml);
            }
            $kept = new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections(new YamlFiscalPresets($presets, \App\Tests\Support\ShippedLanguages::catalogue())));
            self::assertSame([], $kept->of($credit)->fixedCharges);
            self::assertSame(['TIMBRE' => ChargeLeftOut::Kept], $kept->chargesLeftOut($credit));
        } finally {
            \array_map(unlink(...), glob($presets.'/*') ?: []);
            rmdir($presets);
        }
    }

    public function testARequestThatReadTheDraftBeforeAnotherIssuedItIsRefusedOnceItHoldsTheInvoice(): void
    {
        $draft = $this->draft($this->customer('standard', null));
        $readAsDraft = clone $draft;
        $this->workflow->issue($this->company, $draft->getId(), null);
        $this->invoices->staleReads[$draft->getId()->toRfc4122()] = $readAsDraft;

        try {
            $this->workflow->issue($this->company, $draft->getId(), null);
            self::fail('an issued invoice was issued again from a copy read while it was a draft');
        } catch (InvoiceNotDraft) {
        }

        self::assertSame([InvoiceStatus::Issued, 'FAC-2026-09-00001'], [$draft->getStatus(), $draft->getNumber()]);
        self::assertSame([1, 1], [\count($this->audit->entries), \count($this->events->published)]);
        $next = $this->workflow->issue($this->company, $this->draft($this->customer('standard', null))->getId(), null);
        self::assertSame('FAC-2026-09-00002', $next->getNumber(), 'the refused attempt took no number');
    }

    public function testACreditNoteIssuedTwiceAtOnceCreditsItsInvoiceOnce(): void
    {
        $invoice = $this->workflow->issue($this->company, $this->draft($this->customer('standard', null))->getId(), null);
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $this->invoices->save($credit);
        $readAsDraft = clone $credit;
        $this->workflow->issue($this->company, $credit->getId(), null);
        $this->invoices->staleReads[$credit->getId()->toRfc4122()] = $readAsDraft;

        try {
            $this->workflow->issue($this->company, $credit->getId(), null);
            self::fail('an issued credit note was issued again from a copy read while it was a draft');
        } catch (InvoiceNotDraft) {
        }

        self::assertSame(['AV-2026-09-00001', '12.900', '0.000'], [$credit->getNumber(), $invoice->getIssuedFigures()?->amountCredited, $invoice->getIssuedFigures()?->amountDue]);
    }

    public function testTermsTheDraftStatesWinOverTheCustomersAndAStandardCustomerPrintsNoMention(): void
    {
        $customer = $this->customer('standard', null);
        $this->change->change(new SettingContext($this->company, customerId: $customer->getId()), 'document.payment_terms_days', SettingLevel::Customer, 60, null);

        $invoice = $this->workflow->issue($this->company, $this->draft($customer, new InvoiceHeader(paymentTermsDays: 0))->getId(), null);

        self::assertSame([0, '2026-09-15', 'fr', [], null, null], [$invoice->getHeader()->paymentTermsDays, $invoice->getDueDate()?->format('Y-m-d'), $invoice->getLanguage(), $invoice->getMentionKeys(), $invoice->getLatePenaltyText(), $invoice->getFooter()]);
    }

    public function testWhatCannotBeIssuedStaysADraftAndTellsNobody(): void
    {
        $customer = $this->customer('standard', null);
        $empty = $this->draft($customer, lines: []);
        try {
            $this->workflow->issue($this->company, $empty->getId(), null);
            self::fail('an invoice without a line was issued');
        } catch (InvalidInvoice $refused) {
            self::assertSame('lines', $refused->field);
        }

        $invoice = $this->draft($customer);
        try {
            $this->workflow->issue($this->globex, $invoice->getId(), null);
            self::fail('another company issued the invoice');
        } catch (InvoiceNotFound) {
        }

        self::assertSame([[InvoiceStatus::Draft, null], [InvoiceStatus::Draft, null]], [[$empty->getStatus(), $empty->getNumber()], [$invoice->getStatus(), $invoice->getNumber()]]);
        self::assertSame([[], [], 0], [$this->audit->entries, $this->events->published, $this->transactions->committed]);
    }

    /**
     * A draft saved before its company's VAT regime or its customer's changed still carries what the regime now leaves
     * out: issuing it would print the regime's « no VAT » mention over the VAT it charges. The issue is refused as the
     * save is, naming the line, and nothing is numbered; which tax goes is the person's to say.
     */
    public function testATaxTheRegimeNowLeavesOutRefusesTheIssueBeforeANumberIsTaken(): void
    {
        $customer = $this->customer('standard', null);
        $draft = $this->draft($customer);
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: self::MATRICULE, addressLine1: 'Rue de Marseille', city: 'Tunis', vatRegime: 'forfaitaire'), new \DateTimeImmutable());

        try {
            $this->workflow->issue($this->company, $draft->getId(), null);
            self::fail('a forfaitaire company issued an invoice charging VAT under the mention that it charges none');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines[0].taxComponentIds', 'The forfaitaire regime does not charge TVA19.'], [$refused->field, $refused->getMessage()]);
        }
        self::assertSame([InvoiceStatus::Draft, null, [], 0], [$draft->getStatus(), $draft->getNumber(), $this->audit->entries, $this->transactions->committed]);

        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: self::MATRICULE, addressLine1: 'Rue de Marseille', city: 'Tunis'), new \DateTimeImmutable());
        $exported = $this->draft($customer);
        $now = $this->clock->now();
        $customer->revise($customer->getNumber(), $customer->getProfile(), $customer->getGroup(), new CustomerTaxRegime('TN', 'export', 'fiscal.regime.export', [TaxFamily::Vat], 'fiscal.mention.tn.export', 0, $now), [], $customer->isActive(), $now);
        try {
            $this->workflow->issue($this->company, $exported->getId(), null);
            self::fail('an invoice charged VAT to a customer whose regime now leaves it out');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines[0].taxComponentIds', 'The export regime does not charge TVA19.'], [$refused->field, $refused->getMessage()]);
        }
        self::assertNull($exported->getNumber());

        // A regime is data: one a preset writes leaving out the stamp refuses the document's own tax the same way.
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $stamped = $this->draft($customer, null, [new InvoiceLineDetails(null, 'Pièce', '1', $unit, '10', null, [])]);
        $customer->revise($customer->getNumber(), $customer->getProfile(), $customer->getGroup(), new CustomerTaxRegime('TN', 'unstamped', 'fiscal.regime.export', [TaxFamily::Stamp], null, 0, $now), [], $customer->isActive(), $now);
        try {
            $this->workflow->issue($this->company, $stamped->getId(), null);
            self::fail('an invoice carried a document tax its customer\'s regime now leaves out');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['documentTaxComponentIds', 'The unstamped regime does not charge TIMBRE.'], [$refused->field, $refused->getMessage()]);
        }
        self::assertNull($stamped->getNumber());
    }

    /**
     * A credit note gives back what its invoice charged, under the regime that invoice was issued in: an invoice charged
     * VAT before its company moved to the forfaitaire regime is corrected with that VAT, or it could never be corrected.
     */
    public function testACreditNoteGivesBackTheTaxesItsInvoiceChargedWhateverTheRegimeIsNow(): void
    {
        $invoice = $this->workflow->issue($this->company, $this->draft($this->customer('standard', null))->getId(), null);
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: self::MATRICULE, addressLine1: 'Rue de Marseille', city: 'Tunis', vatRegime: 'forfaitaire'), new \DateTimeImmutable());
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $this->invoices->save($credit);

        $this->workflow->issue($this->company, $credit->getId(), null);

        self::assertSame(['AV-2026-09-00001', '-12.900'], [$credit->getNumber(), $credit->getIssuedFigures()?->amountDue]);
    }

    public function testAMentionThatCannotBeFilledRefusesTheIssueBeforeANumberIsTakenAndWhatFillsItIsKept(): void
    {
        new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, $this->series, ShippedFiscalPresets::scales(), $this->clock)
            ->handle($atelier = new Company('Atelier', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable()));
        $this->companies->companies[] = $atelier;
        $atelier->reviseProfile(new CompanyProfile(legalName: 'Atelier SARL', identifiers: ['siren' => '732829320', 'siret' => '73282932000074'], addressLine1: '12 rue des Forges', postalCode: '69007', city: 'Lyon'), new \DateTimeImmutable());
        $now = $this->clock->now();
        $customer = Customer::create($atelier, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Garage Martin', identifiers: ['siren' => '542065479'], billingAddress: new PostalAddress('3 avenue Foch', null, '75016', 'Paris', 'FR')), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $this->units->ofCodeInCompany('C62', $atelier->getId());
        $vat = $this->taxes->ofCodeInCompany('TVA20', $atelier->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $draft = Invoice::create($atelier, $this->establishments->ofCompany($atelier->getId())[0], $customer, new InvoiceHeader(operationCategory: OperationCategory::Services), [new InvoiceLineDetails(null, 'Réglage', '1', $unit, '100', null, [$vat])], [], $now);
        $this->invoices->save($draft);

        try {
            $this->workflow->issue($atelier, $draft->getId(), null);
            self::fail('a French invoice was issued without the rate of its late payment penalties');
        } catch (MentionDatumMissing $refused) {
            self::assertSame(['fiscal.mention.fr.late_payment', 'document.late_payment_rate'], [$refused->mention, $refused->datum]);
        }
        self::assertSame([InvoiceStatus::Draft, null, [], 0], [$draft->getStatus(), $draft->getNumber(), $this->audit->entries, $this->transactions->committed]);

        $this->change->change(new SettingContext($atelier), 'document.late_payment_rate', SettingLevel::Company, '12 %', null);
        $issued = $this->workflow->issue($atelier, $draft->getId(), null);
        $this->change->change(new SettingContext($atelier), 'document.late_payment_rate', SettingLevel::Company, '15 %', null);

        self::assertSame(['FA-2026-09-00001', ['fiscal.mention.fr.late_payment' => ['rate' => '12 %']]], [$issued->getNumber(), $issued->getMentionParameters()]);
    }

    /** @param list<InvoiceLineDetails>|null $lines */
    private function draft(Customer $customer, ?InvoiceHeader $header = null, ?array $lines = null): Invoice
    {
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        $vat = $this->taxes->ofCodeInCompany('TVA19', $this->company->getId());
        $stamp = $this->taxes->ofCodeInCompany('TIMBRE', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        self::assertNotNull($stamp);
        $establishment = $this->establishments->ofCompany($this->company->getId())[0];
        $taxes = [] === $customer->getTaxRegime()->getExcludedFamilies() ? [$vat] : [];
        $invoice = Invoice::create($this->company, $establishment, $customer, $header ?? new InvoiceHeader(), $lines ?? [new InvoiceLineDetails(null, 'Pièce', '1', $unit, '10', null, $taxes)], [$stamp], $this->clock->now());
        $this->invoices->save($invoice);

        return $invoice;
    }

    /** A deposit draft drawn from the quote, one line at that net price with VAT 19 %, so its net is the price. */
    private function deposit(Customer $customer, Uuid $quoteId, string $price): Invoice
    {
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        $vat = $this->taxes->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $establishment = $this->establishments->ofCompany($this->company->getId())[0];
        $deposit = Invoice::create($this->company, $establishment, $customer, new InvoiceHeader(), [new InvoiceLineDetails(null, 'Acompte', '1', $unit, $price, null, [$vat])], [], $this->clock->now(), $quoteId, true);
        $this->invoices->save($deposit);

        return $deposit;
    }

    /**
     * A draft of one line at each price, VAT 19 %, carrying the stamp and the withholding.
     *
     * @param list<string> $prices
     */
    private function withholdingDraft(array $prices): Invoice
    {
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        $vat = $this->taxes->ofCodeInCompany('TVA19', $this->company->getId());
        $stamp = $this->taxes->ofCodeInCompany('TIMBRE', $this->company->getId());
        $withholding = $this->taxes->ofCodeInCompany('RS1', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        self::assertNotNull($stamp);
        self::assertNotNull($withholding);
        $lines = \array_map(static fn (string $price): InvoiceLineDetails => new InvoiceLineDetails(null, 'Pièce', '1', $unit, $price, null, [$vat]), $prices);
        $invoice = Invoice::create($this->company, $this->establishments->ofCompany($this->company->getId())[0], $this->customer('standard', null), new InvoiceHeader(), $lines, [$stamp, $withholding], $this->clock->now());
        $this->invoices->save($invoice);

        return $invoice;
    }

    /** A credit note of the line at `$index` alone, with the document taxes its invoice charged. */
    private function creditOf(Invoice $invoice, int $index): Invoice
    {
        $credit = Invoice::creditNoteFor($invoice, 'Retour', $this->clock->now());
        $line = $invoice->getLines()[$index];
        $taxes = \array_map(static fn (InvoiceTax $tax): TaxComponent => $tax->getTaxComponent(), $credit->getDocumentTaxes());
        $credit->revise($credit->getEstablishment(), $credit->getCustomer(), $credit->getHeader(), [
            new InvoiceLineDetails($line->getProduct(), $line->getDescription(), $line->getQuantity(), $line->getUnit(), $line->getUnitPriceNet(), $line->getDiscountRate(), \array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes())),
        ], $taxes, $this->clock->now());
        $this->invoices->save($credit);

        return $credit;
    }

    private function customer(string $regime, ?string $mentionKey): Customer
    {
        $now = $this->clock->now();
        $families = null === $mentionKey ? [] : [TaxFamily::Vat];

        return Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Carthage Conseil', identifiers: self::MATRICULE, billingAddress: new PostalAddress('Rue de Rome', null, '1000', 'Tunis', 'TN')), null, new CustomerTaxRegime('TN', $regime, 'fiscal.regime.'.$regime, $families, $mentionKey, 0, $now), [], $now);
    }
}
