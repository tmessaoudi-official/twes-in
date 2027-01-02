<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Application;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Application\DeliveryNoteRoom;
use App\Module\Invoices\Application\GoodsAlreadyOut;
use App\Module\Invoices\Application\InvoiceInput;
use App\Module\Invoices\Application\InvoiceLineInput;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Application\Receiver\InvoiceReceiverSettings;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\InvoiceLineTax;
use App\Module\Invoices\Domain\Model\InvoiceTax;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Receivers\ChooseReceiver;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCustomers;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryInvoices;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryReceiverContacts;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemorySourceDeliveryNoteLines;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\RecordingDomainEvents;
use App\Tests\Support\ShelfLinePrices;
use App\Tests\Support\ShippedDepositDeductions;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\ShippedLanguages;
use App\Tests\Support\TaxIncludedPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ManageInvoicesTest extends TestCase
{
    private const int LINES_MOST = 50;

    private MockClock $clock;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private InMemoryCustomers $customers;
    private InMemoryProducts $products;
    private InMemoryAuditTrail $audit;
    private ProvisionCompany $provision;
    private ManageInvoices $manage;
    private InMemorySourceDeliveryNoteLines $sourceLines;
    private InMemoryInvoices $invoices;
    private InvoiceTotals $totals;
    private Company $company;
    private ChangeSettings $change;
    private InMemoryReceiverContacts $contacts;
    /** @var \Closure(?YamlFiscalPresets=): ManageInvoices the use case, a new document's prices typed on what these presets say, the shipped ones when null */
    private \Closure $make;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-09-15 09:00:00');
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $this->provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), $this->clock);
        $this->customers = new InMemoryCustomers();
        $this->products = new InMemoryProducts();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->totals = new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections());
        $settings = new InMemorySettings();
        $catalog = new SettingCatalog([new BusinessDefaultSettings(ShippedLanguages::catalogue()), new InvoiceReceiverSettings()]);
        $resolve = new ResolveSettings($catalog, $settings);
        $this->change = new ChangeSettings($catalog, $settings, $resolve, new InMemoryAuditTrail($settingTransactions = new FakeTransactions()), $this->clock, $settingTransactions, new RecordingDomainEvents(), new \App\Shared\Application\Phones\TypedPhones(new \App\Shared\Infrastructure\Intl\LibPhoneNumbers(new \Symfony\Component\Translation\IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Tests\Support\RecordingLiveChanges());
        $this->invoices = new InMemoryInvoices();
        $this->sourceLines = new InMemorySourceDeliveryNoteLines();
        $this->contacts = new InMemoryReceiverContacts();
        $make = fn (?YamlFiscalPresets $presets = null): ManageInvoices => new ManageInvoices($this->invoices, $transactions, $this->customers, $this->products, $this->units, $this->taxes, $this->establishments, $this->totals, $this->audit, $this->clock, new ShelfLinePrices(), new ExcludedTaxFamilies(ShippedFiscalPresets::presets()), new DeliveryNoteRoom($this->sourceLines, $this->invoices), ShippedDepositDeductions::of($this->invoices, $this->totals), ShippedFiscalPresets::presets(), new InMemoryRecordVersions(), new ParameterListLimits([ListLimits::DOCUMENT_LINES => self::LINES_MOST]), new ChooseReceiver($this->contacts), new ReadSetting($resolve), new GoodsAlreadyOut($this->invoices), ShippedFiscalPresets::taxBases($presets));
        $this->make = $make;
        $this->manage = $make();
        $this->invoices->transactions = $transactions;
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($this->company);
    }

    public function testAnInvoiceKeepsTheBasisItsPricesWereTypedOnWhateverTheCompanyChoosesSince(): void
    {
        $included = $this->typingTaxIncluded();
        $customer = $this->customer();
        $line = new InvoiceLineInput(null, 'Vis', '2', $this->unit('C62')->getId(), '119', null, [$this->tax('TVA19')->getId()]);

        $figures = $this->manage->preview($this->company, $this->input($customer, [$line], []), null)->totals;
        $invoice = $this->manage->create($this->company, $this->input($customer, [$line], []), null);

        self::assertSame(['200.000', '38.000', '238.000'], [$figures->subtotalNet, $figures->totalTax, $figures->total], 'a price typed tax included holds its tax');
        self::assertSame([TaxBasis::Inclusive, '238.000'], [$invoice->getTaxBasis(), $this->totals->of($invoice)->total]);

        $this->manage = ($this->make)();
        $revised = $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [$line], [], new InvoiceHeader(customerReference: 'BC 12')), null);
        self::assertSame([TaxBasis::Inclusive, '238.000'], [$revised->getTaxBasis(), $this->totals->of($revised)->total], 'a choice made since never moves a draft');
        self::assertSame('238.000', $this->manage->preview($this->company, $this->input($customer, [$line], []), $invoice->getId())->totals->total);
        self::assertSame(TaxBasis::Inclusive, $this->manage->duplicate($this->company, $invoice->getId(), null)->getTaxBasis(), 'its copy holds the prices as they were typed');
        self::assertSame(TaxBasis::Inclusive, $this->manage->draftFromModel($this->company, $invoice->getId(), [])->getTaxBasis(), 'as does each invoice of its schedule');
        self::assertSame([TaxBasis::Exclusive, '283.220'], [($net = $this->manage->create($this->company, $this->input($customer, [$line], []), null))->getTaxBasis(), $this->totals->of($net)->total], 'a new one is typed as the company chooses now');
        $included->remove();
    }

    public function testADiscountOfAnInvoiceTypedTaxIncludedIsHeldToWhatItsLinesWereTypedAt(): void
    {
        $included = $this->typingTaxIncluded();
        $customer = $this->customer();
        $line = new InvoiceLineInput(null, 'Vis', '2', $this->unit('C62')->getId(), '119', null, [$this->tax('TVA19')->getId()]);

        $all = $this->manage->create($this->company, $this->input($customer, [$line], [], new InvoiceHeader(discountAmount: '238')), null);
        self::assertSame('0.000', $this->totals->of($all)->total, 'the whole of the prices typed, above their net');

        try {
            $this->manage->create($this->company, $this->input($customer, [$line], [], new InvoiceHeader(discountAmount: '238.001')), null);
            self::fail('A discount above the prices typed was taken.');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['discountAmount', 'discount_above_total'], [$refused->field, $refused->reason]);
        }
        $included->remove();
    }

    public function testAProductsNetPriceNeverStartsALineTypedTaxIncluded(): void
    {
        $included = $this->typingTaxIncluded();
        try {
            $this->manage->create($this->company, $this->input($this->customer(), [new InvoiceLineInput($this->product(['TVA19'])->getId(), null, '1')], []), null);
            self::fail('A net price was read as one typed tax included.');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines[0].unitPriceNet', 'price_typed_tax_included'], [$refused->field, $refused->reason]);
        }
        $included->remove();
    }

    public function testLinesPricedOnOneBasisNeverJoinADraftPricedOnTheOther(): void
    {
        $line = new InvoiceLineDetails(null, 'Vis', '1', $this->unit('C62'), '119', null, [$this->tax('TVA19')]);
        $draft = $this->manage->create($this->company, $this->input($this->customer(), [new InvoiceLineInput(null, 'Vis', '1', $this->unit('C62')->getId(), '10', null, [])], []), null);

        try {
            $this->manage->appendLines($this->company, $draft->getId(), [$line], [], null, TaxBasis::Inclusive);
            self::fail('A price typed tax included joined net ones.');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines', 'tax_basis_differs'], [$refused->field, $refused->reason]);
        }
        self::assertCount(1, $draft->getLines());
    }

    /** From here on the company's prices are typed tax included, on a copy of its preset that allows it. */
    private function typingTaxIncluded(): TaxIncludedPresets
    {
        $included = new TaxIncludedPresets('inclusive');
        $this->manage = ($this->make)($included->read());

        return $included;
    }

    public function testALineNamingAProductStartsFromItAndDropsTheTaxesTheCustomersRegimeDoesNotCharge(): void
    {
        $customer = $this->customer('export', [TaxFamily::Vat]);
        $product = $this->product(['FODEC', 'TVA19']);
        $actor = Uuid::v7();

        $invoice = $this->manage->create($this->company, $this->input($customer, [new InvoiceLineInput($product->getId(), null, '2')]), $actor);

        self::assertSame([$invoice], $this->manage->list($this->company));
        self::assertSame($invoice, $this->manage->get($this->company, $invoice->getId()));
        self::assertTrue($invoice->getEstablishment()->isDefault(), 'an invoice without an establishment is the default one\'s');
        $line = $invoice->getLines()[0];
        self::assertSame(['Portable 14"', 'C62', '1250.0000', null], [$line->getDescription(), $line->getUnit()->getCode(), $line->getUnitPriceNet(), $line->getDiscountRate()]);
        self::assertSame(['FODEC'], \array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $line->getTaxes()));
        $entry = $this->audit->entries[0];
        self::assertSame(['invoice', 'invoice.created', $actor, [], $this->company->getId()], [$entry->entityType, $entry->action, $entry->actorUserId, $entry->changes, $entry->companyId]);
    }

    public function testAnExportRegimeExcludingTheLevyAndTheStampAsTheTextsSayIsAPresetChangeAlone(): void
    {
        // docs/fiscal/TN.md § 9: the texts exempt an export from FODEC and the stamp too; the preset keeps [vat] until
        // the accountant confirms, and the change is then its excluded families, no code.
        $export = $this->customer('export', [TaxFamily::Vat, TaxFamily::Levy, TaxFamily::Stamp]);

        $invoice = $this->manage->create($this->company, $this->input($export, [new InvoiceLineInput($this->product(['FODEC', 'TVA19'])->getId(), null, '1')]), null);

        self::assertSame([], \array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $invoice->getLines()[0]->getTaxes()), 'neither VAT nor FODEC on an exported line');
        self::assertSame([], $this->documentTaxCodes($invoice->getDocumentTaxes()), 'no stamp on an export invoice');
    }

    public function testDocumentTaxesLeftOutAreTheCompanysDefaultsAndTheCustomersOwnLessWhatItsRegimeRefuses(): void
    {
        $payer = $this->customer('standard', [], [$this->tax('RS1')->getId()]);
        $invoice = $this->manage->create($this->company, $this->input($payer, []), null);
        self::assertSame(['TIMBRE', 'RS1'], $this->documentTaxCodes($invoice->getDocumentTaxes()));

        $unstamped = $this->customer('unstamped', [TaxFamily::Stamp], [$this->tax('RS1')->getId(), $this->tax('TVA19')->getId()], 'CLI-0002');
        $invoice = $this->manage->create($this->company, $this->input($unstamped, []), null);
        self::assertSame(['RS1'], $this->documentTaxCodes($invoice->getDocumentTaxes()), 'no stamp for a regime refusing it, and a line tax default stays on lines');

        $this->retire($this->tax('TIMBRE'));
        $invoice = $this->manage->create($this->company, $this->input($this->customer(), []), null);
        self::assertSame([], $this->documentTaxCodes($invoice->getDocumentTaxes()), 'a retired default is not offered');
    }

    public function testDocumentTaxesAnInvoiceStatesAreItsCompanysActiveOnesTheRegimeCharges(): void
    {
        $customer = $this->customer();
        $invoice = $this->manage->create($this->company, $this->input($customer, [], [$this->tax('RS1')->getId()]), null);
        self::assertSame(['RS1'], $this->documentTaxCodes($invoice->getDocumentTaxes()), 'stating them leaves the defaults out');
        self::assertSame([], $this->documentTaxCodes($this->manage->create($this->company, $this->input($customer, [], []), null)->getDocumentTaxes()), 'an empty list is none');

        $this->assertRefused('documentTaxComponentIds', fn () => $this->manage->create($this->company, $this->input($customer, [], [Uuid::v7()]), null));
        $this->assertRefused('documentTaxComponentIds', fn () => $this->manage->create($this->company, $this->input($this->customer('unstamped', [TaxFamily::Stamp], number: 'CLI-0002'), [], [$this->tax('TIMBRE')->getId()]), null));

        $kept = $this->manage->create($this->company, $this->input($customer, [], [$this->tax('TIMBRE')->getId()]), null);
        $this->retire($this->tax('TIMBRE'));
        $this->assertRefused('documentTaxComponentIds', fn () => $this->manage->create($this->company, $this->input($customer, [], [$this->tax('TIMBRE')->getId()]), null));
        $this->manage->revise($this->company, $kept->getId(), $this->input($customer, [], [$this->tax('TIMBRE')->getId()], new InvoiceHeader(customerReference: 'kept')), null);
        self::assertSame(['TIMBRE'], $this->documentTaxCodes($kept->getDocumentTaxes()), 'a retired tax stays on the draft that already names it');
    }

    public function testAFreeLineThatStatesNoTaxesStartsFromTheCompanysDefaultVatAndNotFromNothing(): void
    {
        $free = new InvoiceLineInput(null, 'Main d\'œuvre', '1', $this->unit('C62')->getId(), '100');

        $invoice = $this->manage->create($this->company, $this->input($this->customer(), [$free]), null);

        self::assertSame(['TVA19'], \array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $invoice->getLines()[0]->getTaxes()), 'labour is charged the default VAT, as a counter sale would be');
    }

    public function testAFreeLineKeepsWhatItStatesEvenWhenThatIsNoTaxAtAll(): void
    {
        $exempt = new InvoiceLineInput(null, 'Débours', '1', $this->unit('C62')->getId(), '100', null, []);

        $invoice = $this->manage->create($this->company, $this->input($this->customer(), [$exempt]), null);

        self::assertSame([], $invoice->getLines()[0]->getTaxes(), 'a person who clears the boxes means no VAT');
    }

    public function testTheDefaultVatOfAFreeLineIsLeftOutWhereTheCustomersRegimeRefusesVat(): void
    {
        $free = new InvoiceLineInput(null, 'Main d\'œuvre', '1', $this->unit('C62')->getId(), '100');

        $invoice = $this->manage->create($this->company, $this->input($this->customer('export', [TaxFamily::Vat]), [$free]), null);

        self::assertSame([], $invoice->getLines()[0]->getTaxes());
    }

    public function testACompanyOnAVatFreeRegimeChargesNoVatToAnyCustomer(): void
    {
        $this->company = new Company('Atelier', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        $this->provision->handle($this->company);
        $this->company->reviseProfile(new CompanyProfile(vatRegime: 'franchise'), new \DateTimeImmutable());
        $customer = $this->customer();

        $invoice = $this->manage->create($this->company, $this->input($customer, [new InvoiceLineInput($this->product(['TVA20'])->getId(), null, '1')]), null);

        self::assertSame([], \array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $invoice->getLines()[0]->getTaxes()), 'franchise leaves the product\'s VAT out (EXT-03)');
        $stated = new InvoiceLineInput(null, 'Conseil', '1', $this->unit('C62')->getId(), '100', null, [$this->tax('TVA20')->getId()]);
        try {
            $this->manage->create($this->company, $this->input($customer, [$stated]), null);
            self::fail('a franchise company charged VAT');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['lines[0].taxComponentIds', 'The franchise regime does not charge TVA20.'], [$refused->field, $refused->getMessage()]);
        }
    }

    public function testTheTotalsApplyTheLineDiscountTheDocumentDiscountTheStampAndTheWithholding(): void
    {
        $customer = $this->customer();
        $line = new InvoiceLineInput(null, 'Conseil', '1', $this->unit('C62')->getId(), '1000', '10', [$this->tax('TVA19')->getId()]);
        $taxes = [$this->tax('TIMBRE')->getId(), $this->tax('RS1')->getId()];

        $totals = $this->totals->of($this->manage->create($this->company, $this->input($customer, [$line], $taxes), null));

        // 1000 less 10 % is 900, VAT 171: 1071 reaches the 1000 threshold, so 1 % of it is withheld; the stamp is outside.
        self::assertSame(['900.000', '171.000', '1072.000', '1061.290'], [$totals->subtotalNet, $totals->totalTax, $totals->total, $totals->amountDue]);
        self::assertSame([['RS1', '10.710']], \array_map(static fn ($tax): array => [$tax->code, $tax->amount], $totals->withholdings));

        $totals = $this->totals->of($this->manage->create($this->company, $this->input($customer, [$line], $taxes, new InvoiceHeader(discountAmount: '100')), null));

        // 800 after the document discount, VAT 152: 952 is under the threshold, nothing is withheld.
        self::assertSame(['900.000', '100.000', '800.000', '152.000', '953.000', '953.000', []], [$totals->subtotalNet, $totals->documentDiscount, $totals->netAfterDocumentDiscount, $totals->totalTax, $totals->total, $totals->amountDue, $totals->withholdings]);
    }

    public function testADocumentDiscountFitsTheCurrencyAndNeverExceedsTheLines(): void
    {
        $line = new InvoiceLineInput(null, 'Conseil', '1', $this->unit('C62')->getId(), '900', null, []);
        $this->assertRefused('discountAmount', fn () => $this->manage->create($this->company, $this->input($this->customer(), [$line], [], new InvoiceHeader(discountAmount: '900.001')), null));
        self::assertSame('900.000', $this->totals->of($this->manage->create($this->company, $this->input($this->customer(), [$line], [], new InvoiceHeader(discountAmount: '900')), null))->documentDiscount);

        $euros = new Company('Dupont', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        $this->provision->handle($euros);
        $regime = new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $this->clock->now());
        $client = Customer::create($euros, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Dupont SA'), null, $regime, [], $this->clock->now());
        $this->customers->save($client);
        $unit = $this->units->ofCodeInCompany('C62', $euros->getId());
        self::assertNotNull($unit);
        $this->assertRefused('discountAmount', fn () => $this->manage->create($euros, new InvoiceInput($client->getId(), null, new InvoiceHeader(discountAmount: '1.005'), [new InvoiceLineInput(null, 'Conseil', '1', $unit->getId(), '100', null, [])], []), null));
    }

    public function testARevisionIsAuditedWithTheNamesOfTheFieldsItChangedAndADraftIsCancelledOnce(): void
    {
        $customer = $this->customer();
        $invoice = $this->manage->create($this->company, $this->input($customer, [], []), null);

        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [], [], new InvoiceHeader(paymentTermsDays: 60)), null);
        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [], [], new InvoiceHeader(paymentTermsDays: 60)), null);
        $cancelled = $this->manage->cancel($this->company, $invoice->getId(), null);

        self::assertSame(InvoiceStatus::Cancelled, $cancelled->getStatus());
        self::assertSame(['invoice.created', 'invoice.revised', 'invoice.cancelled'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries), 'an identical revision is not audited');
        self::assertSame(['fields' => ['paymentTermsDays']], $this->audit->entries[1]->changes);
        $this->expectException(InvoiceTransitionRefused::class);
        $this->manage->cancel($this->company, $invoice->getId(), null);
    }

    public function testARequestThatReadTheDraftBeforeAnotherCancelledItChangesNothing(): void
    {
        $customer = $this->customer();
        $invoice = $this->manage->create($this->company, $this->input($customer, [], []), null);
        $readAsDraft = clone $invoice;
        $this->manage->cancel($this->company, $invoice->getId(), null);
        $this->invoices->staleReads[$invoice->getId()->toRfc4122()] = $readAsDraft;

        try {
            $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [], [], new InvoiceHeader(paymentTermsDays: 60)), null);
            self::fail('a cancelled invoice was revised from a copy read while it was a draft');
        } catch (InvoiceNotDraft) {
        }
        try {
            $this->manage->cancel($this->company, $invoice->getId(), null);
            self::fail('a cancelled invoice was cancelled again from a copy read while it was a draft');
        } catch (InvoiceTransitionRefused) {
        }

        self::assertSame(['invoice.created', 'invoice.cancelled'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
    }

    public function testADraftOfDeliveryNoteLinesKeepsWhereTheyCameFromAndALineClaimsNoOtherOne(): void
    {
        $customer = $this->customer('standard', [], [$this->tax('RS1')->getId()]);
        $establishment = array_find($this->establishments->ofCompany($this->company->getId()), static fn ($e): bool => $e->isDefault());
        self::assertNotNull($establishment);
        [$first, $second] = [Uuid::v7(), Uuid::v7()];
        $actor = Uuid::v7();
        $line = fn (Uuid $from): InvoiceLineDetails => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TVA19')], $from);

        $invoice = $this->manage->createFromLines($this->company, $establishment, $customer, new InvoiceHeader(customerReference: 'PO-7'), [$line($first), $line($second)], ['deliveryNoteIds' => ['n1']], $actor);

        self::assertSame([$invoice], $this->manage->list($this->company));
        self::assertEquals([$first, $second], $this->sources($invoice->getLines()));
        self::assertSame('PO-7', $invoice->getHeader()->customerReference);
        self::assertSame(['TIMBRE', 'RS1'], $this->documentTaxCodes($invoice->getDocumentTaxes()), 'the document taxes a draft leaving them out has');
        $entry = $this->audit->entries[0];
        self::assertSame(['invoice.created', ['deliveryNoteIds' => ['n1']], $actor], [$entry->action, $entry->changes, $entry->actorUserId]);

        $carried = fn (?Uuid $from): InvoiceLineInput => new InvoiceLineInput(null, 'Pièce', '1', $this->unit('C62')->getId(), '10', null, [$this->tax('TVA19')->getId()], $from);
        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [$carried($second), $carried(null)], [$this->tax('TIMBRE')->getId()]), null);
        self::assertEquals([$second, null], $this->sources($invoice->getLines()), 'a revision keeps a line it carried and adds one written by hand');
        $this->assertRefused('lines[1].sourceDeliveryNoteLineId', fn () => $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [$carried($second), $carried($first)]), null));
        $this->assertRefused('lines[0].sourceDeliveryNoteLineId', fn () => $this->manage->create($this->company, $this->input($customer, [$carried($second)]), null));
    }

    public function testARevisionReadsWhatIsLeftOfItsNoteLinesUnderTheirNotesLock(): void
    {
        // Read without it, revising one draft while the same note was added to another invoiced 15 of 10 units.
        $customer = $this->customer();
        $establishment = array_find($this->establishments->ofCompany($this->company->getId()), static fn ($e): bool => $e->isDefault());
        self::assertNotNull($establishment);
        $from = Uuid::v7();
        $invoice = $this->manage->createFromLines($this->company, $establishment, $customer, new InvoiceHeader(), [new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TVA19')], $from)], [], null);

        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, [new InvoiceLineInput(null, 'Pièce', '2', $this->unit('C62')->getId(), '10', null, [$this->tax('TVA19')->getId()], $from)]), null);

        self::assertEquals([[$from]], $this->sourceLines->locked);
    }

    /**
     * A draft written from lines already written, a delivery note's or a quote's, holds no more lines than a request may
     * hand in (`ListLimits`): a hundred notes added to one draft would otherwise make it one no later save is accepted on.
     */
    public function testADraftOfLinesAlreadyWrittenHoldsNoMoreThanTheLimit(): void
    {
        $customer = $this->customer();
        $establishment = array_find($this->establishments->ofCompany($this->company->getId()), static fn ($e): bool => $e->isDefault());
        self::assertNotNull($establishment);
        $lines = fn (int $count): array => \array_map(fn (): InvoiceLineDetails => new InvoiceLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', null, [$this->tax('TVA19')], Uuid::v7()), range(1, $count));

        $this->assertRefused('lines', fn () => $this->manage->createFromLines($this->company, $establishment, $customer, new InvoiceHeader(), $lines(self::LINES_MOST + 1), [], null));
        self::assertSame([], $this->manage->list($this->company), 'nothing is drafted');

        $invoice = $this->manage->createFromLines($this->company, $establishment, $customer, new InvoiceHeader(), $lines(self::LINES_MOST - 1), [], null);
        $this->manage->appendLines($this->company, $invoice->getId(), $lines(1), [], null);
        self::assertCount(self::LINES_MOST, $invoice->getLines(), 'up to the limit, lines are added');
        $this->assertRefused('lines', fn () => $this->manage->appendLines($this->company, $invoice->getId(), $lines(1), [], null));
    }

    public function testAnotherCompanysInvoiceIsNotFound(): void
    {
        $globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($globex);
        $invoice = $this->manage->create($this->company, $this->input($this->customer(), [], []), null);

        $this->expectException(InvoiceNotFound::class);
        $this->manage->get($globex, $invoice->getId());
    }

    public function testTheDraftNamesWhoReceivedItsGoodsKeepsThemAsCopiedAndNamesNobodyWhereTheCustomersInvoicesDoNot(): void
    {
        $customer = $this->customer();
        $ahmed = Uuid::v7();
        $this->contacts->contacts[$customer->getId()->toRfc4122()][$ahmed->toRfc4122()] = 'Ahmed Ben Salah';
        $lines = [new InvoiceLineInput($this->product([])->getId(), null, '1')];

        $invoice = $this->manage->create($this->company, $this->input($customer, $lines, receivedBy: new ReceiverChoice($ahmed->toRfc4122())), null);
        self::assertEquals(Receiver::named('Ahmed Ben Salah', $ahmed), $invoice->getHeader()->receivedBy);

        $this->contacts->contacts[$customer->getId()->toRfc4122()][$ahmed->toRfc4122()] = 'Ahmed B. Salah';
        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, $lines, receivedBy: new ReceiverChoice($ahmed->toRfc4122(), 'Ahmed Ben Salah')), null);
        self::assertSame('Ahmed Ben Salah', $invoice->getHeader()->receivedBy?->name, 'sent back as read, the name the draft copied is kept');

        $this->manage->preview($this->company, $this->input($customer, $lines, receivedBy: new ReceiverChoice(name: 'Sami', addToContacts: true, mayAddContacts: true)), $invoice->getId());
        self::assertSame([], $this->contacts->added, 'a preview writes no contact');

        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, $lines, receivedBy: new ReceiverChoice(name: ' Sami ', addToContacts: true, mayAddContacts: true)), null);
        self::assertSame(['Sami', [[$customer->getId()->toRfc4122(), 'Sami']]], [$invoice->getHeader()->receivedBy->name, $this->contacts->added]);
        $last = array_last($this->audit->entries);
        self::assertNotNull($last);
        self::assertSame(['invoice.revised', ['fields' => ['receivedBy']]], [$last->action, $last->changes], 'the journal keeps the field, never the name');

        $this->manage->revise($this->company, $invoice->getId(), $this->input($customer, $lines), null);
        self::assertNull($invoice->getHeader()->receivedBy, 'left out, nobody');

        $services = [new InvoiceLineInput(null, 'Pose', '1', $this->unit('C62')->getId(), '10')];
        $this->assertRefusedFor('receiver_off', fn () => $this->manage->create($this->company, $this->input($customer, $services, receivedBy: new ReceiverChoice(name: 'Sami')), null), 'an invoice handing no goods names nobody');

        $atCustomer = new SettingContext($this->company, customerId: $customer->getId());
        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'required', null);
        $this->manage->create($this->company, $this->input($customer, $lines), null);

        $this->change->change($atCustomer, InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, 'off', null);
        $this->assertRefusedFor('receiver_off', fn () => $this->manage->create($this->company, $this->input($customer, $lines, receivedBy: new ReceiverChoice(name: 'Sami', addToContacts: true, mayAddContacts: true)), null), 'the customer\'s invoices name nobody');
        $this->assertRefusedFor('receiver_off', fn () => $this->manage->preview($this->company, $this->input($customer, $lines, receivedBy: new ReceiverChoice(name: 'Sami')), null), 'nor does a preview');
        $this->assertRefusedFor('unknown_choice', fn () => $this->manage->create($this->company, $this->input($customer, $lines, receivedBy: new ReceiverChoice(Uuid::v7()->toRfc4122())), null), 'a contact of no customer');
        self::assertCount(1, $this->contacts->added, 'nobody added by a refusal');
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefusedFor(string $reason, \Closure $attempt, string $case): void
    {
        try {
            $attempt();
            self::fail("accepted: $case");
        } catch (InvalidInvoice $refused) {
            self::assertSame(['receivedBy', $reason], [$refused->field, $refused->reason], $case);
        }
    }

    /**
     * @param list<InvoiceLineInput> $lines
     * @param list<Uuid>|null        $documentTaxes
     */
    private function input(Customer $customer, array $lines, ?array $documentTaxes = null, InvoiceHeader $header = new InvoiceHeader(), ?ReceiverChoice $receivedBy = null): InvoiceInput
    {
        return new InvoiceInput($customer->getId(), null, $header, $lines, $documentTaxes, $receivedBy);
    }

    /**
     * @param list<TaxFamily> $excluded
     * @param list<Uuid>      $defaultTaxes
     */
    private function customer(string $regime = 'standard', array $excluded = [], array $defaultTaxes = [], string $number = 'CLI-0001'): Customer
    {
        $taxRegime = new CustomerTaxRegime($this->company->getFiscalPreset(), $regime, 'fiscal.regime.'.$regime, $excluded, null, 0, $this->clock->now());
        $customer = Customer::create($this->company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, $taxRegime, $defaultTaxes, $this->clock->now());
        $this->customers->save($customer);

        return $customer;
    }

    /** @param list<string> $taxes */
    private function product(array $taxes): Product
    {
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250'), $this->unit('C62'), null, \array_map(fn (string $code): Uuid => $this->tax($code)->getId(), $taxes), $this->clock->now());
        $this->products->save($product);

        return $product;
    }

    private function unit(string $code): Unit
    {
        $unit = $this->units->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function tax(string $code): TaxComponent
    {
        $tax = $this->taxes->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax;
    }

    /** Retires a tax, everything else as it is. */
    private function retire(TaxComponent $tax): void
    {
        $tax->revise($tax->getName(), $tax->getRate(), $tax->getAmount(), $tax->getThreshold(), $tax->entersVatBase(), $tax->isDefault(), false, $tax->getExemptionMention(), $tax->getSortOrder(), 3, $this->clock->now());
    }

    /**
     * @param list<\App\Module\Invoices\Domain\Model\InvoiceLine> $lines
     *
     * @return list<Uuid|null>
     */
    private function sources(array $lines): array
    {
        return \array_map(static fn ($line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $lines);
    }

    /**
     * @param list<InvoiceTax> $taxes
     *
     * @return list<string>
     */
    private function documentTaxCodes(array $taxes): array
    {
        return \array_map(static fn (InvoiceTax $tax): string => $tax->getCode(), $taxes);
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefused(string $field, \Closure $attempt): void
    {
        try {
            $attempt();
            self::fail("$field accepted");
        } catch (InvalidInvoice $refused) {
            self::assertSame($field, $refused->field);
        }
    }
}
