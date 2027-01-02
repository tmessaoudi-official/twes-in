<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\DeliveryNotes\Application;

use App\Files\Application\Files;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Domain\Calculation\QuantityTotal;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Customers\Infrastructure\Module\CustomersModule;
use App\Module\DeliveryNotes\Application\DeliveryNoteNotFound;
use App\Module\DeliveryNotes\Application\DeliveryNotePage;
use App\Module\DeliveryNotes\Application\DeliveryNoteSettings;
use App\Module\DeliveryNotes\Application\DeliveryNoteTotals;
use App\Module\DeliveryNotes\Application\PrintDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNotePrint;
use App\Module\DeliveryNotes\Infrastructure\Module\DeliveryNotesModule;
use App\Module\DeliveryNotes\Infrastructure\Scheduler\StoreMissingDeliveryNotePdfsEveryQuarterHour;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\ModuleRegistry\Application\ModuleCatalog;
use App\ModuleRegistry\Application\ModuleStates;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\PdfRenderingFailed;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryDeliveryNotes;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryFileStorage;
use App\Tests\Support\InMemoryModuleStates;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemoryStoredFiles;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\NoInvoicesToDeliver;
use App\Tests\Support\NoQuotesToDeliver;
use App\Tests\Support\RecordingDeliveryNoteTemplate;
use App\Tests\Support\RecordingDomainEvents;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class PrintDeliveryNoteTest extends TestCase
{
    private MockClock $clock;
    private InMemoryUnits $units;
    private InMemoryEstablishments $establishments;
    private InMemoryDeliveryNotes $notes;
    private InMemoryFileStorage $storage;
    private InMemoryStoredFiles $records;
    private FakePdfRenderer $renderer;
    private RecordingDeliveryNoteTemplate $template;
    private ChangeSettings $change;
    private PrintDeliveryNote $print;
    private DocumentNames $names;
    private InMemoryTaxComponents $taxes;
    private Company $company;
    private Customer $customer;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-09-15 09:00:00');
        $this->units = new InMemoryUnits();
        $this->establishments = new InMemoryEstablishments();
        new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes = new InMemoryTaxComponents(), $this->units, $this->establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), $this->clock)
            ->handle($this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));
        $this->notes = new InMemoryDeliveryNotes();
        $this->storage = new InMemoryFileStorage();
        $this->records = new InMemoryStoredFiles();
        $this->renderer = new FakePdfRenderer();
        $this->template = new RecordingDeliveryNoteTemplate();
        $settings = new InMemorySettings();
        $catalog = new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new DeliveryNoteSettings(), new PresentationSettings(\App\Tests\Support\ShippedLanguages::catalogue())]);
        $resolve = new ResolveSettings($catalog, $settings);
        $this->change = new ChangeSettings($catalog, $settings, $resolve, new InMemoryAuditTrail($settingTransactions = new FakeTransactions()), $this->clock, $settingTransactions, new RecordingDomainEvents(), new \App\Shared\Application\Phones\TypedPhones(new \App\Shared\Infrastructure\Intl\LibPhoneNumbers(new \Symfony\Component\Translation\IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Tests\Support\RecordingLiveChanges());
        $this->print = new PrintDeliveryNote(
            $this->notes,
            new DeliveryNoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales()),
            $this->template,
            $this->renderer,
            new Files($this->storage, $this->records, $this->clock),
            new ReadSetting($resolve),
            $this->names = new DocumentNames($this->taxes),
            new FakeTransactions(),
            new NoQuotesToDeliver(),
            new NoInvoicesToDeliver(),
            self::createStub(PassFailures::class),
        );
        $now = $this->clock->now();
        $this->customer = Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
    }

    public function testADraftIsRenderedOnRequestWatermarkedAndNeverStored(): void
    {
        $draft = $this->draft();

        $printed = $this->print->pdf($this->company, $draft->getId());

        self::assertSame('delivery-note-'.$draft->getId()->toRfc4122().'.pdf', $printed->fileName);
        self::assertStringStartsWith('%PDF-', $printed->contents);
        self::assertCount(1, $this->template->pages);
        $page = $this->template->pages[0];
        self::assertSame([$draft, DeliveryNotePage::DRAFT, true, 'fr', ''], [$page->note, $page->watermark, $page->showPrices, $page->language, $page->printedNotes]);
        self::assertSame('200.000', $page->totals->total);
        self::assertSame([[], [], null], [$this->records->files, $this->storage->contents, $draft->getPdfFile()]);
    }

    public function testTheGoodsAreCountedInEachUnitOnceThereAreSeveralLines(): void
    {
        $this->print->pdf($this->company, $this->draft(3)->getId());
        $this->print->pdf($this->company, $this->draft()->getId());

        [$several, $one] = $this->template->pages;
        self::assertSame(['6'], \array_map(static fn ($each) => $each->quantity, $several->quantities));
        self::assertSame([], $one->quantities, 'one line already says it');
    }

    public function testAValidatedNoteIsStoredOnceThenServedAsStored(): void
    {
        $note = $this->validated();

        $this->print->storeIssued($this->company->getId(), $note->getId());
        $this->print->storeIssued($this->company->getId(), $note->getId());

        self::assertCount(1, $this->records->files, 'a note keeps the one PDF it was issued with');
        $file = $this->records->files[0];
        self::assertSame([$file, 'BL-2026-00001.pdf', 'application/pdf'], [$note->getPdfFile(), $file->getOriginalName(), $file->getMime()]);
        self::assertNull($this->template->pages[0]->watermark);

        $printed = $this->print->pdf($this->company, $note->getId());

        self::assertSame('BL-2026-00001.pdf', $printed->fileName);
        self::assertSame($this->storage->contents[$file->getStorageKey()], $printed->contents);
        self::assertCount(1, $this->renderer->rendered, 'a stored PDF is served, never rendered again');
        $note->markInvoiced(Uuid::v7(), new \DateTimeImmutable());
        self::assertSame($printed->contents, $this->print->pdf($this->company, $note->getId())->contents, 'an invoiced note prints as it was issued');
        self::assertCount(1, $this->renderer->rendered);

        $this->expectException(DeliveryNoteNotFound::class);
        $this->print->pdf(new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()), $note->getId());
    }

    public function testWhenTheRendererFailedAtIssueTheFirstDownloadStoresThePdf(): void
    {
        $note = $this->validated();
        $this->renderer->failing = true;
        try {
            $this->print->storeIssued($this->company->getId(), $note->getId());
            self::fail('a PDF was stored without being rendered');
        } catch (PdfRenderingFailed) {
        }
        self::assertSame([[], null], [$this->records->files, $note->getPdfFile()]);

        $this->renderer->failing = false;
        $printed = $this->print->pdf($this->company, $note->getId());

        self::assertCount(1, $this->records->files);
        self::assertSame($this->records->files[0], $note->getPdfFile());
        self::assertSame($this->storage->contents[$this->records->files[0]->getStorageKey()], $printed->contents);
    }

    /**
     * Each page sent to a renderer that never answers holds the one worker for as long as it is waited for, the mails
     * with it: after a few in a row the pass ends, for the companies still to come too.
     */
    public function testAPassEndsOnceTheRendererStoppedAnsweringWhateverIsLeftToStore(): void
    {
        for ($count = 0; $count < 5; ++$count) {
            $this->validated();
        }
        $this->renderer->silent = true;

        $this->pass($this->company)();
        self::assertSame(3 + 1, $this->renderer->asked, 'a few unanswered in a row are enough, a blank page among them');

        $this->renderer->silent = false;
        $this->pass($this->company)();
        self::assertCount(5, $this->records->files, 'the next pass stores them all once it answers');
    }

    /** The storage waited for in vain holds the worker as the renderer does, each document rendered for nothing first. */
    public function testAPassEndsOnceTheStorageStoppedAnsweringForEveryCompany(): void
    {
        for ($count = 0; $count < 5; ++$count) {
            $this->validated();
        }
        $this->storage->silent = true;

        $this->pass($this->company, $this->company)();
        self::assertSame(3, $this->storage->askedInVain, 'a few unanswered in a row are enough');

        $this->storage->silent = false;
        $this->pass($this->company)();
        self::assertCount(5, $this->records->files, 'the next pass stores them all once it answers');
    }

    public function testARendererThatStoppedAnsweringIsNotAskedAgainForTheNextCompany(): void
    {
        for ($count = 0; $count < 2; ++$count) {
            $this->validated();
        }
        $this->renderer->silent = true;

        $this->pass($this->company, $this->company)();

        self::assertSame(3 + 1, $this->renderer->asked, 'two for the first company, one for the second, then a blank page');
    }

    /** A page the renderer refuses says nothing of the others: they are all tried. */
    public function testAPassGoesPastEveryPageTheRendererRefuses(): void
    {
        for ($count = 0; $count < 5; ++$count) {
            $this->validated();
        }
        $this->renderer->failing = true;

        $this->pass($this->company)();

        self::assertSame(5, $this->renderer->asked);
    }

    /** Pages that hang the renderer by themselves, the oldest ones: every pass would meet them first and stop there. */
    public function testPagesThatHangTheRendererDoNotHoldBackTheOnesAfterThem(): void
    {
        for ($count = 0; $count < 4; ++$count) {
            $this->validated(number: 'HANGS-'.$count);
        }
        $this->validated();
        $this->validated();
        $this->renderer->hangsOn = 'HANGS';

        $this->pass($this->company)();

        self::assertCount(2, $this->records->files);
    }

    /** Each is waited for all the same, so a pass gives up on them in the end, the renderer answering or not. */
    public function testAPassEndsAfterADozenPagesThatHangTheRenderer(): void
    {
        for ($count = 0; $count < 15; ++$count) {
            $this->validated(number: 'HANGS-'.$count);
        }
        $this->renderer->hangsOn = 'HANGS';

        $this->pass($this->company)();

        self::assertSame(12 + 3, $this->renderer->asked, 'twelve documents, and a blank page after every third');
    }

    private function pass(Company ...$companies): StoreMissingDeliveryNotePdfsEveryQuarterHour
    {
        return new StoreMissingDeliveryNotePdfsEveryQuarterHour(InMemoryCompanies::holding(...$companies), new ModuleStates(new ModuleCatalog([new CustomersModule(), new ProductsModule(), new DeliveryNotesModule()]), new InMemoryModuleStates()), $this->print, self::createStub(PassFailures::class), new NullLogger(), 50);
    }

    public function testTheCustomersSettingsChooseWhetherPricesShowAndTheLanguage(): void
    {
        $atCustomer = new SettingContext($this->company, customerId: $this->customer->getId());
        $this->change->change($atCustomer, 'delivery_note.show_prices', SettingLevel::Customer, false, null);
        $this->change->change($atCustomer, 'document.language', SettingLevel::Customer, 'en', null);
        $this->change->change(new SettingContext($this->company), 'document.printed_notes', SettingLevel::Company, 'Goods travel at the customer\'s risk.', null);

        $this->print->pdf($this->company, $this->draft()->getId());
        $this->change->change($atCustomer, 'delivery_note.reception_block', SettingLevel::Customer, false, null);
        $this->print->pdf($this->company, $this->draft()->getId());

        $page = $this->template->pages[0];
        self::assertSame([false, 'en', 'Goods travel at the customer\'s risk.', true], [$page->showPrices, $page->language, $page->printedNotes, $page->receptionBlock], 'the reception block is printed unless a level leaves it out');
        self::assertFalse($this->template->pages[1]->receptionBlock);
    }

    public function testItsUnitsAndTaxesAreNamedInItsLanguage(): void
    {
        $this->change->change(new SettingContext($this->company, customerId: $this->customer->getId()), 'document.language', SettingLevel::Customer, 'ar', null);

        $this->print->pdf($this->company, $this->draft(lineCount: 2)->getId());

        self::assertSame(['وحدة'], \array_map(static fn (QuantityTotal $each): string => $each->unitName, $this->template->pages[0]->quantities));
        self::assertSame('معلوم الطابع الجبائي', $this->template->pages[0]->names->taxes['TIMBRE'] ?? null);
    }

    /**
     * A note has no copy: once validated, what it prints is its original, which names its units and taxes as it was
     * validated with, whenever it is first rendered and whatever the company's switch says.
     */
    public function testANoteFirstRenderedAfterARenamePrintsTheNamesItWasValidatedWith(): void
    {
        $this->renderer->failing = true;
        $note = $this->validated();
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        $stamp = $this->taxes->ofCodeInCompany('TIMBRE', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($stamp);
        $validatedWith = [$unit->nameIn('fr'), $stamp->nameIn('fr')];
        self::assertTrue($unit->revise($unit->getName(), $unit->getDecimals(), true, $unit->getSortOrder(), $this->clock->now(), [...$unit->getNames(), 'fr' => 'Pièce renommée']));
        self::assertTrue($stamp->revise($stamp->getName(), $stamp->getRate(), $stamp->getAmount(), $stamp->getThreshold(), $stamp->entersVatBase(), $stamp->isDefault(), true, $stamp->getExemptionMention(), $stamp->getSortOrder(), 3, $this->clock->now(), [...$stamp->getNames(), 'fr' => 'Timbre renommé']));
        $this->change->change(new SettingContext($this->company), 'document.names_as_issued', SettingLevel::Company, false, null);
        $this->renderer->failing = false;

        $this->print->pdf($this->company, $note->getId());

        $page = $this->template->pages[0];
        self::assertNull($page->watermark);
        self::assertSame($validatedWith, [$page->names->units['C62'] ?? null, $page->names->taxes['TIMBRE'] ?? null]);
    }

    /** The article an exemption mention names comes from the customer's chain, as an invoice's does; blank names none. */
    public function testTheExemptionReferenceComesFromTheCustomersSettings(): void
    {
        $this->print->pdf($this->company, $this->draft()->getId());
        $atCustomer = new SettingContext($this->company, customerId: $this->customer->getId());
        $this->change->change($atCustomer, 'document.exemption_reference', SettingLevel::Customer, '  article 10 du code de la TVA ', null);
        $this->print->pdf($this->company, $this->draft()->getId());

        self::assertSame([null, 'article 10 du code de la TVA'], [$this->template->pages[0]->exemptionReference, $this->template->pages[1]->exemptionReference]);
    }

    // docs/SPEC.md § 7, 2026-09-25 12:45, row 130: a printed note follows the company's formats, never the person printing it.
    public function testANotePrintsTheCompanysDateAndNumberFormatNotAPersonsOwn(): void
    {
        $this->change->change(new SettingContext($this->company), 'presentation.number-format', SettingLevel::Company, 'dot-comma', null);
        $this->change->change(new SettingContext($this->company, userId: Uuid::v7()), 'presentation.date-format', SettingLevel::User, 'mdy', null);

        $this->print->pdf($this->company, $this->draft()->getId());

        self::assertSame(['auto', 'dot-comma'], [$this->template->pages[0]->dateFormat, $this->template->pages[0]->numberFormat]);
    }

    public function testACancelledNoteIsRenderedStampedAndWhatWasStoredStays(): void
    {
        $note = $this->validated();
        $this->print->storeIssued($this->company->getId(), $note->getId());
        $stored = $this->storage->contents;
        $note->cancel($this->clock->now());

        $printed = $this->print->pdf($this->company, $note->getId());

        self::assertSame(DeliveryNotePage::CANCELLED, $this->template->pages[1]->watermark);
        self::assertStringContainsString('cancelled', $printed->contents);
        self::assertSame([$stored, 1], [$this->storage->contents, \count($this->records->files)]);
    }

    public function testACancelledNotePrintsTheLanguagePricesReceptionBlockNotesAndFormatsItWasValidatedWith(): void
    {
        $note = $this->validated(new DeliveryNotePrint('en', false, false, new PrintSettings('Goods travel at the customer\'s risk.', 'ymd', 'dot-comma')));
        $atCustomer = new SettingContext($this->company, customerId: $this->customer->getId());
        $this->change->change($atCustomer, 'document.language', SettingLevel::Customer, 'fr', null);
        $this->change->change($atCustomer, 'delivery_note.show_prices', SettingLevel::Customer, true, null);
        $this->change->change($atCustomer, 'delivery_note.reception_block', SettingLevel::Customer, true, null);
        $this->change->change(new SettingContext($this->company), 'document.printed_notes', SettingLevel::Company, 'Nouvelles notes', null);
        $this->change->change(new SettingContext($this->company), 'presentation.date-format', SettingLevel::Company, 'dmy', null);
        $note->cancel($this->clock->now());

        $this->print->pdf($this->company, $note->getId());
        $this->print->pdf($this->company, $this->draft()->getId());

        [$cancelled, $today] = $this->template->pages;
        self::assertSame(
            ['en', false, false, 'Goods travel at the customer\'s risk.', 'ymd', 'dot-comma'],
            [$cancelled->language, $cancelled->showPrices, $cancelled->receptionBlock, $cancelled->printedNotes, $cancelled->dateFormat, $cancelled->numberFormat],
        );
        self::assertSame(
            ['fr', true, true, 'Nouvelles notes', 'dmy', 'auto'],
            [$today->language, $today->showPrices, $today->receptionBlock, $today->printedNotes, $today->dateFormat, $today->numberFormat],
            'a draft prints today\'s settings',
        );
    }

    /** A note printed again keeps the look it was validated in, unless the company reprints in today's; its content stays. */
    public function testANotePrintedAgainKeepsTheLookItWasValidatedInUnlessTheCompanyReprintsInTodays(): void
    {
        $note = $this->validated(new DeliveryNotePrint('en', false, false, new PrintSettings('Goods travel at the customer\'s risk.', 'ymd', 'dot-comma', design: new DocumentDesign(DocumentLayout::Modern, '#123456'))));
        $company = new SettingContext($this->company);
        $this->change->change($company, 'document.layout', SettingLevel::Company, 'compact', null);
        $this->change->change($company, 'document.accent', SettingLevel::Company, '#654321', null);
        $note->cancel($this->clock->now());

        $this->print->pdf($this->company, $note->getId());
        $this->change->change($company, 'document.look_as_issued', SettingLevel::Company, false, null);
        $this->print->pdf($this->company, $note->getId());

        [$kept, $today] = $this->template->pages;
        self::assertSame([DocumentLayout::Modern, '#123456'], [$kept->design->layout, $kept->design->accent]);
        self::assertSame([DocumentLayout::Compact, '#654321'], [$today->design->layout, $today->design->accent]);
        self::assertSame(['en', false, 'Goods travel at the customer\'s risk.', 'ymd'], [$today->language, $today->showPrices, $today->printedNotes, $today->dateFormat], 'the content stays as validated');
    }

    private function draft(int $lineCount = 1): DeliveryNote
    {
        $unit = $this->units->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $note = DeliveryNote::create($this->company, $this->establishments->ofCompany($this->company->getId())[0], $this->customer, new DeliveryNoteHeader(), array_fill(
            0,
            $lineCount,
            new DeliveryNoteLineDetails(null, 'Pièce', '2', $unit, '100', []),
        ), $this->clock->now());
        $this->notes->save($note);

        return $note;
    }

    private function validated(DeliveryNotePrint $print = new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), string $number = 'BL-2026-00001'): DeliveryNote
    {
        $note = $this->draft();
        $note->validate($number, new \DateTimeImmutable('2026-09-15'), $print, $this->names->now($this->company, $print->language, \array_map(static fn (DeliveryNoteLine $line): Unit => $line->getUnit(), $note->getLines())), $this->clock->now());
        $note->releaseEvents();

        return $note;
    }
}
