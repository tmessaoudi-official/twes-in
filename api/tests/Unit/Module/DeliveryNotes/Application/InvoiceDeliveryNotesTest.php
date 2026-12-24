<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\DeliveryNotes\Application;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\DeliveryNotes\Application\Invoicing\InvoiceDeliveryNotes;
use App\Module\DeliveryNotes\Application\Invoicing\InvoicingCheckRow;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNotePrint;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Invoices\Application\DeliveryNoteRoom;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Model\InvoiceLineTax;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Infrastructure\DeliveryNotes\ManagedInvoiceDrafts;
use App\Module\Invoices\Infrastructure\DeliveryNotes\RepositoryInvoicedLines;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Shared\Infrastructure\Intl\LibPhoneNumbers;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use App\Tenancy\Application\Establishment\EstablishmentDetails;
use App\Tenancy\Application\Establishment\ManageEstablishments;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCustomers;
use App\Tests\Support\InMemoryDeliveryNotes;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryInvoices;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemorySourceDeliveryNoteLines;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\KeptNames;
use App\Tests\Support\NoQuotesToDeliver;
use App\Tests\Support\ShelfLinePrices;
use App\Tests\Support\ShippedDepositDeductions;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Uid\Uuid;

final class InvoiceDeliveryNotesTest extends TestCase
{
    private MockClock $clock;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private InMemoryNumberingSeries $series;
    private InMemoryDeliveryNotes $notes;
    private InMemoryInvoices $invoices;
    private InMemoryAuditTrail $audit;
    private FakeTransactions $transactions;
    private InvoiceDeliveryNotes $invoicing;
    private Company $company;
    private Company $globex;
    private Customer $customer;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-09-15 09:00:00', 'UTC');
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $this->series = new InMemoryNumberingSeries();
        $provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, $this->series, ShippedFiscalPresets::scales(), $this->clock);
        $provision->handle($this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));
        $provision->handle($this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));
        $this->notes = new InMemoryDeliveryNotes();
        $this->invoices = new InMemoryInvoices();
        $this->transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($this->transactions);
        // The notes are held while they are read, as the database holds their rows.
        $this->notes->transactions = $this->transactions;
        $manage = new ManageInvoices($this->invoices, new FakeTransactions(), new InMemoryCustomers(), new InMemoryProducts(), $this->units, $this->taxes, $this->establishments, new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections()), $this->audit, $this->clock, new ShelfLinePrices(), new ExcludedTaxFamilies(ShippedFiscalPresets::presets()), new DeliveryNoteRoom(new InMemorySourceDeliveryNoteLines(), $this->invoices), ShippedDepositDeductions::of($this->invoices, new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections())), ShippedFiscalPresets::presets(), new InMemoryRecordVersions(), new ParameterListLimits([ListLimits::DOCUMENT_LINES => 1000]), new \App\Shared\Application\Receivers\ChooseReceiver(new \App\Tests\Support\InMemoryReceiverContacts()), new \App\Settings\Application\ReadSetting(new \App\Settings\Application\ResolveSettings(new \App\Settings\Application\SettingCatalog([new \App\Module\Invoices\Application\Receiver\InvoiceReceiverSettings()]), new \App\Tests\Support\InMemorySettings())));
        $this->invoicing = new InvoiceDeliveryNotes($this->notes, new RepositoryInvoicedLines($this->invoices), new ManagedInvoiceDrafts($manage, $this->invoices), $this->transactions, $this->audit, $this->clock, NoQuotesToDeliver::discounts($this->notes, new RepositoryInvoicedLines($this->invoices)), new ParameterListLimits([ListLimits::SELECTION => 120]));
        $this->customer = $this->customer($this->company);
    }

    public function testAnInvoiceIsDraftedFromNotesOfOneCustomerCopyingTheirLinesInTheOrderTheyWereNumbered(): void
    {
        $first = $this->note('BL-2026-00001', [
            new DeliveryNoteLineDetails(null, 'Portable 14"', '2', $this->unit('C62'), '1250', [$this->tax('FODEC'), $this->tax('TVA19')]),
            new DeliveryNoteLineDetails(null, 'Transport', '1', $this->unit('C62'), '30', [$this->tax('TVA19')]),
        ], new DeliveryNoteHeader(customerReference: 'PO-7'));
        $first->deliver($this->clock->now(), $this->clock->now(), ReceiverRule::Optional);
        $second = $this->note('BL-2026-00002', header: new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-12'), customerReference: 'PO-7'));
        $actor = Uuid::v7();

        $invoice = $this->drafted($this->invoicing->draftInvoice($this->company, [$second->getId(), $first->getId()], $actor));

        self::assertSame([$invoice], $this->invoices->invoices);
        self::assertSame([InvoiceStatus::Draft, $this->customer, $first->getEstablishment()], [$invoice->getStatus(), $invoice->getCustomer(), $invoice->getEstablishment()]);
        self::assertSame(['2026-09-15', 'PO-7', null], [$invoice->getHeader()->supplyDate?->format('Y-m-d'), $invoice->getHeader()->customerReference, $invoice->getHeader()->paymentTermsDays], 'supplied the day the last goods were delivered');
        $lines = $invoice->getLines();
        self::assertEquals(array_map(static fn (DeliveryNoteLine $line): Uuid => $line->getId(), [...$first->getLines(), ...$second->getLines()]), array_map(static fn (InvoiceLine $line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $lines));
        self::assertSame(
            [['Portable 14"', '2.000', '1250.0000', null, ['FODEC', 'TVA19']], ['Transport', '1.000', '30.0000', null, ['TVA19']], ['Pièce', '1.000', '10.0000', null, []]],
            array_map(static fn (InvoiceLine $line): array => [$line->getDescription(), $line->getQuantity(), $line->getUnitPriceNet(), $line->getDiscountRate(), array_map(static fn (InvoiceLineTax $tax): string => $tax->getCode(), $line->getTaxes())], $lines),
        );
        self::assertSame(1, $this->transactions->committed);
        $entry = $this->audit->entries[0];
        self::assertSame(
            ['invoice', $invoice->getId(), 'invoice.created', $actor, ['deliveryNoteIds' => [$first->getId()->toRfc4122(), $second->getId()->toRfc4122()]]],
            [$entry->entityType, $entry->entityId, $entry->action, $entry->actorUserId, $entry->changes],
        );
        self::assertSame([DeliveryNoteStatus::Delivered, DeliveryNoteStatus::Validated], [$first->getStatus(), $second->getStatus()], 'the notes wait for the invoice to be issued');

        $lone = $this->note('BL-2026-00003', header: new DeliveryNoteHeader(customerReference: 'PO-8'));
        $alone = $this->drafted($this->invoicing->draftInvoice($this->company, [$lone->getId()], null));
        self::assertSame([null, 'PO-8'], [$alone->getHeader()->supplyDate, $alone->getHeader()->customerReference]);
        $mixed = $this->drafted($this->invoicing->draftInvoice($this->company, [$this->note('BL-2026-00004', header: new DeliveryNoteHeader(customerReference: 'PO-8'))->getId(), $this->note('BL-2026-00005', header: new DeliveryNoteHeader(customerReference: 'PO-9'))->getId()], null));
        self::assertNull($mixed->getHeader()->customerReference, 'notes naming different references name none');
    }

    /** Where the counter is not padded, or grows a digit, 9 still comes before 10. */
    public function testNotesOfOneDayComeInTheOrderTheirSeriesNumberedThem(): void
    {
        [$tenth, $ninth] = [$this->note('BL-10'), $this->note('BL-9')];

        $invoice = $this->drafted($this->invoicing->draftInvoice($this->company, [$tenth->getId(), $ninth->getId()], null));

        self::assertEquals([$ninth->getLines()[0]->getId(), $tenth->getLines()[0]->getId()], array_map(static fn (InvoiceLine $line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $invoice->getLines()));
    }

    public function testWhatCannotBeInvoicedIsRefusedAndDraftsNothing(): void
    {
        $mine = $this->note('BL-2026-00001');
        $otherCustomers = $this->note('BL-2026-00002', customer: $this->customer($this->company, 'CLI-0002'));
        $branch = new ManageEstablishments($this->establishments, $this->series, ShippedFiscalPresets::presets(), new InMemoryAuditTrail($branchTransactions = new FakeTransactions()), $this->clock, $branchTransactions, new InMemoryRecordVersions(), $phones = new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Shared\Application\StoredContacts($phones))
            ->create($this->company, new EstablishmentDetails('001', 'Sfax', null, null, null, null, null, null, false), null);
        $fromTheBranch = $this->note('BL-2026-00003', establishment: $branch);
        $theirs = $this->note('BL-2026-00001', company: $this->globex);

        foreach ([
            'no note' => [],
            'a note named twice' => [$mine->getId(), $mine->getId()],
            'a note of no one' => [Uuid::v7()],
            "another company's note" => [$theirs->getId()],
            'notes of two customers' => [$mine->getId(), $otherCustomers->getId()],
            'notes of two establishments' => [$mine->getId(), $fromTheBranch->getId()],
        ] as $case => $ids) {
            try {
                $this->invoicing->draftInvoice($this->company, $ids, null);
                self::fail("$case was invoiced");
            } catch (InvalidDeliveryNote $refused) {
                self::assertSame('deliveryNoteIds', $refused->field, $case);
            }
        }

        $draft = DeliveryNote::create($this->company, $this->establishment($this->company), $this->customer, new DeliveryNoteHeader(), [new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', [])], $this->clock->now());
        $this->notes->save($draft);
        $cancelled = $this->note('BL-2026-00004');
        $cancelled->cancel($this->clock->now());
        $invoiced = $this->note('BL-2026-00005');
        $invoiced->markInvoiced(Uuid::v7(), $this->clock->now());
        foreach (['a draft' => $draft, 'a cancelled note' => $cancelled, 'an invoiced note' => $invoiced] as $case => $note) {
            try {
                $this->invoicing->draftInvoice($this->company, [$mine->getId(), $note->getId()], null);
                self::fail("$case was invoiced");
            } catch (DeliveryNoteTransitionRefused $refused) {
                $said = null === $note->getNumber() ? ['note_draft_not_invoiceable', []] : ['note_not_invoiceable', ['reference' => $note->getNumber()]];
                self::assertSame($said, [$refused->reason, $refused->params], "$case, named by its number only once it has one");
            }
        }
        self::assertSame([[], []], [$this->invoices->invoices, $this->audit->entries]);

        $held = $this->drafted($this->invoicing->draftInvoice($this->company, [$mine->getId()], null));
        try {
            $this->invoicing->draftInvoice($this->company, [$mine->getId()], null);
            self::fail('a note on a draft invoice was invoiced again');
        } catch (DeliveryNoteTransitionRefused $refused) {
            self::assertStringContainsString('invoice', $refused->getMessage());
            self::assertSame(['notes_on_draft_invoice', []], [$refused->reason, $refused->params]);
        }
        $held->cancel($this->clock->now());
        $this->invoicing->draftInvoice($this->company, [$mine->getId()], null);
        self::assertCount(2, $this->invoices->invoices, 'a cancelled draft holds no note');
    }

    public function testWhatDraftingWouldDoWithEachNoteIsSaidBeforeAndChangesNothing(): void
    {
        $mine = $this->note('BL-2026-00001');
        $delivered = $this->note('BL-2026-00002');
        $delivered->deliver($this->clock->now(), $this->clock->now(), ReceiverRule::Optional);
        $otherCustomers = $this->note('BL-2026-00003', customer: $this->customer($this->company, 'CLI-0002'));
        $branch = new ManageEstablishments($this->establishments, $this->series, ShippedFiscalPresets::presets(), new InMemoryAuditTrail($branchTransactions = new FakeTransactions()), $this->clock, $branchTransactions, new InMemoryRecordVersions(), $phones = new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Shared\Application\StoredContacts($phones))
            ->create($this->company, new EstablishmentDetails('001', 'Sfax', null, null, null, null, null, null, false), null);
        $fromTheBranch = $this->note('BL-2026-00004', establishment: $branch);
        $theirs = $this->note('BL-2026-00001', company: $this->globex);
        $draft = DeliveryNote::create($this->company, $this->establishment($this->company), $this->customer, new DeliveryNoteHeader(), [new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', [])], $this->clock->now());
        $this->notes->save($draft);
        $cancelled = $this->note('BL-2026-00005');
        $cancelled->cancel($this->clock->now());
        $invoiced = $this->note('BL-2026-00006');
        $invoiced->markInvoiced(Uuid::v7(), $this->clock->now());
        $held = $this->note('BL-2026-00007');
        $this->invoicing->draftInvoice($this->company, [$held->getId()], null);
        [$invoices, $entries] = [$this->invoices->invoices, $this->audit->entries];
        $nobodys = Uuid::v7();

        $rows = $this->invoicing->check($this->company, [$draft->getId(), $mine->getId(), $nobodys, $theirs->getId(), $delivered->getId(), $mine->getId(), $cancelled->getId(), $invoiced->getId(), $held->getId(), $otherCustomers->getId(), $fromTheBranch->getId()]);

        self::assertSame(
            [
                [$draft->getId(), InvoicingCheckRow::DRAFT],
                [$mine->getId(), null],
                [$nobodys, InvoicingCheckRow::NOT_FOUND],
                [$theirs->getId(), InvoicingCheckRow::NOT_FOUND],
                [$delivered->getId(), null],
                [$cancelled->getId(), InvoicingCheckRow::CANCELLED],
                [$invoiced->getId(), InvoicingCheckRow::INVOICED],
                [$held->getId(), InvoicingCheckRow::NOTHING_LEFT],
                [$otherCustomers->getId(), InvoicingCheckRow::OTHER_CUSTOMER],
                [$fromTheBranch->getId(), InvoicingCheckRow::OTHER_ESTABLISHMENT],
            ],
            array_map(static fn (InvoicingCheckRow $row): array => [$row->id, $row->skipped], $rows),
            'each id once, in the order chosen, against the first note that can be invoiced',
        );
        self::assertSame([null, $mine, null], [$rows[2]->note, $rows[1]->note, $rows[3]->note], "another company's note reads as none");
        self::assertSame([$invoices, $entries], [$this->invoices->invoices, $this->audit->entries], 'a check changes nothing');

        $half = $this->note('BL-2026-00008', [new DeliveryNoteLineDetails(null, 'Pièce', '2', $this->unit('C62'), '10', [])]);
        $this->invoicing->draftInvoice($this->company, [$half->getId()], null, [$half->getLines()[0]->getId()->toRfc4122() => '1']);
        self::assertNull($this->invoicing->check($this->company, [$half->getId()])[0]->skipped, 'a line half taken still has its other half to invoice');

        $rows = $this->invoicing->check($this->company, [$otherCustomers->getId(), $mine->getId()]);
        self::assertSame([null, InvoicingCheckRow::OTHER_CUSTOMER], array_map(static fn (InvoicingCheckRow $row): ?string => $row->skipped, $rows), 'the first note that goes in names the customer');

        $target = $this->drafted($this->invoicing->draftInvoice($this->company, [$mine->getId()], null));
        $rows = $this->invoicing->check($this->company, [$otherCustomers->getId(), $delivered->getId(), $mine->getId()], $target->getId());
        self::assertSame([InvoicingCheckRow::OTHER_CUSTOMER, null, InvoicingCheckRow::NOTHING_LEFT], array_map(static fn (InvoicingCheckRow $row): ?string => $row->skipped, $rows), 'a draft named takes the notes of its customer and establishment, and what it holds is taken');

        foreach (['no note' => [], 'more than a page' => array_map(static fn (): Uuid => Uuid::v7(), range(0, 120))] as $case => $ids) {
            try {
                $this->invoicing->check($this->company, $ids);
                self::fail("$case was checked");
            } catch (InvalidDeliveryNote $refused) {
                // Said on the selection with its limit, so the list says how many it takes rather than « check failed ».
                self::assertSame(['deliveryNoteIds', 'selection_count', ['max' => 120]], [$refused->field, $refused->reason, $refused->params], $case);
            }
        }
        self::assertCount(101, $this->invoicing->check($this->company, array_map(static fn (): Uuid => Uuid::v7(), range(0, 100))), "the operator's limit decides, not a page's");
        try {
            $this->invoicing->check($this->company, [$delivered->getId()], Uuid::v7());
            self::fail('an invoice of no one was a target');
        } catch (InvoiceNotFound) {
        }
        $target->cancel($this->clock->now());
        try {
            $this->invoicing->check($this->company, [$delivered->getId()], $target->getId());
            self::fail('a cancelled invoice was a target');
        } catch (InvoiceNotDraft $refused) {
            self::assertSame(['target_not_draft', []], [$refused->reason, $refused->params]);
        }
    }

    public function testNotesAreAddedToAnExistingDraftOfTheSameCustomerAfterItsOwnLinesAndAuditedAsARevision(): void
    {
        $first = $this->note('BL-2026-00001');
        $second = $this->note('BL-2026-00002', [
            new DeliveryNoteLineDetails(null, 'Câble', '4', $this->unit('C62'), '3', [$this->tax('TVA19')]),
        ]);
        $draft = $this->drafted($this->invoicing->draftInvoice($this->company, [$first->getId()], null));
        $actor = Uuid::v7();

        $this->invoicing->addToDraft($this->company, $draft->getId(), [$second->getId()], $actor);

        self::assertSame([$draft], $this->invoices->invoices, 'the draft itself grows, no second invoice is made');
        self::assertSame(InvoiceStatus::Draft, $draft->getStatus());
        self::assertEquals(
            array_map(static fn (DeliveryNoteLine $line): Uuid => $line->getId(), [...$first->getLines(), ...$second->getLines()]),
            array_map(static fn (InvoiceLine $line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $draft->getLines()),
        );
        self::assertSame([['Pièce', '1.000', 1], ['Câble', '4.000', 2]], array_map(static fn (InvoiceLine $line): array => [$line->getDescription(), $line->getQuantity(), $line->getPosition()], $draft->getLines()));
        $entries = $this->audit->entries;
        $entry = array_pop($entries);
        self::assertNotNull($entry, 'the revision was audited');
        self::assertSame(
            ['invoice', $draft->getId(), 'invoice.revised', $actor, ['fields' => ['lines'], 'deliveryNoteIds' => [$second->getId()->toRfc4122()]]],
            [$entry->entityType, $entry->entityId, $entry->action, $entry->actorUserId, $entry->changes],
        );
    }

    public function testAHalfInvoicedLineIsAddedForTheRestAndNeverTwiceOver(): void
    {
        $line = $this->note('BL-2026-00001', [new DeliveryNoteLineDetails(null, 'Vis', '10', $this->unit('C62'), '1', [$this->tax('TVA19')])]);
        $lineId = $line->getLines()[0]->getId()->toRfc4122();
        $draft = $this->drafted($this->invoicing->draftInvoice($this->company, [$line->getId()], null, [$lineId => '4']));

        $this->invoicing->addToDraft($this->company, $draft->getId(), [$line->getId()], null, [$lineId => '6']);
        // One line per note line, as a revision of the draft requires (audit 2026-10-06, E-3): the rest joins the line
        // already there, where a second line beside it made a draft its own editor could no longer save.
        self::assertSame([['10.000', $lineId]], array_map(static fn (InvoiceLine $each): array => [$each->getQuantity(), $each->getSourceDeliveryNoteLineId()?->toRfc4122()], $draft->getLines()));
        $draft->revise($draft->getEstablishment(), $draft->getCustomer(), $draft->getHeader(), array_map(static fn (InvoiceLine $each): InvoiceLineDetails => new InvoiceLineDetails(
            $each->getProduct(),
            $each->getDescription(),
            $each->getQuantity(),
            $each->getUnit(),
            $each->getUnitPriceNet(),
            $each->getDiscountRate(),
            array_map(static fn (InvoiceLineTax $tax): TaxComponent => $tax->getTaxComponent(), $each->getTaxes()),
            $each->getSourceDeliveryNoteLineId(),
        ), $draft->getLines()), [], $this->clock->now());

        $this->expectException(DeliveryNoteTransitionRefused::class);
        $this->invoicing->addToDraft($this->company, $draft->getId(), [$line->getId()], null);
    }

    public function testWhatCannotBeAddedIsRefusedAndTheDraftIsLeftAsItWas(): void
    {
        $draft = $this->drafted($this->invoicing->draftInvoice($this->company, [$this->note('BL-2026-00001')->getId()], null));
        $otherCustomer = $this->note('BL-2026-00002', customer: $this->customer($this->company, 'CLI-0002'));
        $theirs = $this->note('BL-2026-00001', company: $this->globex);
        $fine = $this->note('BL-2026-00003');
        $before = array_map(static fn (InvoiceLine $line): string => $line->getDescription(), $draft->getLines());
        $audited = \count($this->audit->entries);

        foreach ([
            'a note of another customer' => [InvalidDeliveryNote::class, fn () => $this->invoicing->addToDraft($this->company, $draft->getId(), [$otherCustomer->getId()], null)],
            'a note of another company' => [InvalidDeliveryNote::class, fn () => $this->invoicing->addToDraft($this->company, $draft->getId(), [$theirs->getId()], null)],
            'no note at all' => [InvalidDeliveryNote::class, fn () => $this->invoicing->addToDraft($this->company, $draft->getId(), [], null)],
            'another company\'s invoice' => [InvoiceNotFound::class, fn () => $this->invoicing->addToDraft($this->globex, $draft->getId(), [$fine->getId()], null)],
        ] as $case => [$expected, $attempt]) {
            try {
                $attempt();
                self::fail("$case was accepted");
            } catch (\RuntimeException|\DomainException $refused) {
                self::assertInstanceOf($expected, $refused, $case);
            }
        }
        self::assertSame([$before, $audited], [array_map(static fn (InvoiceLine $line): string => $line->getDescription(), $draft->getLines()), \count($this->audit->entries)]);

        $draft->cancel($this->clock->now());
        try {
            $this->invoicing->addToDraft($this->company, $draft->getId(), [$fine->getId()], null);
            self::fail('a cancelled draft took notes');
        } catch (InvoiceNotDraft $refused) {
            self::assertSame(['invoice_draft_cancelled', []], [$refused->reason, $refused->params]);
        }
    }

    public function testIssuingAnInvoiceMarksTheNotesOfItsLinesInvoicedAndLeavesWhatItCannotMarkAsItWas(): void
    {
        $first = $this->note('BL-2026-00001', [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', []),
            new DeliveryNoteLineDetails(null, 'Pose', '1', $this->unit('C62'), '40', []),
        ]);
        $second = $this->note('BL-2026-00002');
        $cancelled = $this->note('BL-2026-00003');
        $cancelled->cancel($this->clock->now());
        // The notes are invoiced once the invoices issued take all of them, so there is one, as there is when the event is told.
        $invoice = $this->drafted($this->invoicing->draftInvoice($this->company, [$first->getId(), $second->getId()], null));
        self::asIssued($invoice);
        $invoiceId = $invoice->getId();
        $lines = array_map(static fn (DeliveryNoteLine $line): Uuid => $line->getId(), [...$first->getLines(), ...$second->getLines(), ...$cancelled->getLines()]);
        $this->clock->modify('+1 hour');

        $left = $this->invoicing->markInvoiced($this->company->getId(), $invoiceId, 'FAC-2026-00001', $lines);

        self::assertSame([DeliveryNoteStatus::Invoiced, DeliveryNoteStatus::Invoiced, DeliveryNoteStatus::Cancelled], [$first->getStatus(), $second->getStatus(), $cancelled->getStatus()]);
        self::assertTrue($invoiceId->equals($first->getInvoicedByInvoiceId()) && $invoiceId->equals($second->getInvoicedByInvoiceId()));
        self::assertEquals($this->clock->now(), $first->getUpdatedAt());
        self::assertCount(1, $left);
        self::assertStringContainsString('BL-2026-00003', $left[0]);
        self::assertSame(2, $this->transactions->committed, 'one to draft the invoice, one to mark the notes');
        self::assertSame(
            [
                ['delivery_note', $first->getId(), 'delivery_note.invoiced', null, ['invoiceId' => $invoiceId->toRfc4122(), 'number' => 'FAC-2026-00001'], $this->company->getId()],
                ['delivery_note', $second->getId(), 'delivery_note.invoiced', null, ['invoiceId' => $invoiceId->toRfc4122(), 'number' => 'FAC-2026-00001'], $this->company->getId()],
            ],
            array_map(static fn ($entry): array => [$entry->entityType, $entry->entityId, $entry->action, $entry->actorUserId, $entry->changes, $entry->companyId], $this->marked()),
        );

        self::assertSame([], $this->invoicing->markInvoiced($this->company->getId(), $invoiceId, 'FAC-2026-00001', \array_slice($lines, 0, 3)), 'told twice, the invoice marks nothing twice');
        self::assertSame([], $this->invoicing->markInvoiced($this->globex->getId(), Uuid::v7(), 'FAC-2026-00001', $lines), "another company's invoice marks none of this company's notes");
        self::assertCount(2, $this->marked());
        self::assertTrue($invoiceId->equals($first->getInvoicedByInvoiceId()));
    }

    /** @return list<\App\Audit\Application\AuditEntry> the notes marked invoiced, apart from the invoice drafted for them */
    private function marked(): array
    {
        return array_values(array_filter($this->audit->entries, static fn ($entry): bool => InvoiceDeliveryNotes::INVOICED === $entry->action));
    }

    /** What issuing does to a draft, as far as these tests look: the notes' invoicing counts issued invoices only. */
    private static function asIssued(Invoice $invoice): void
    {
        new \ReflectionProperty(Invoice::class, 'status')->setValue($invoice, InvoiceStatus::Issued);
    }

    /** The invoice a use case answered by its id, as the invoices keep it. */
    public function testACompanyInvoicingEachPartyDraftsOneInvoicePerCustomerAndEstablishmentInTheOrderTheNotesWereNumbered(): void
    {
        $other = $this->customer($this->company, 'CLI-0002');
        $branch = new ManageEstablishments($this->establishments, $this->series, ShippedFiscalPresets::presets(), new InMemoryAuditTrail($branchTransactions = new FakeTransactions()), $this->clock, $branchTransactions, new InMemoryRecordVersions(), $phones = new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Shared\Application\StoredContacts($phones))
            ->create($this->company, new EstablishmentDetails('001', 'Sfax', null, null, null, null, null, null, false), null);
        $first = $this->note('BL-2026-00001');
        $theirs = $this->note('BL-2026-00002', customer: $other);
        $fromTheBranch = $this->note('BL-2026-00003', establishment: $branch);
        $second = $this->note('BL-2026-00004');
        $chosen = [$second->getId(), $theirs->getId(), $fromTheBranch->getId(), $first->getId()];

        self::assertSame([null, null, null, null], array_map(static fn (InvoicingCheckRow $row): ?string => $row->skipped, $this->invoicing->check($this->company, $chosen, eachParty: true)), 'no note is left out for its customer or its establishment');
        $drafts = array_map($this->drafted(...), $this->invoicing->draftInvoices($this->company, $chosen, null, eachParty: true));

        $lineOf = static fn (DeliveryNote $note): string => $note->getLines()[0]->getId()->toRfc4122();
        self::assertSame(
            [
                ['CLI-0001', false, [$lineOf($first), $lineOf($second)]],
                ['CLI-0002', false, [$lineOf($theirs)]],
                ['CLI-0001', true, [$lineOf($fromTheBranch)]],
            ],
            array_map(static fn (Invoice $draft): array => [
                $draft->getCustomer()->getNumber(),
                $draft->getEstablishment()->getId()->equals($branch->getId()),
                array_map(static fn (InvoiceLine $line): ?string => $line->getSourceDeliveryNoteLineId()?->toRfc4122(), $draft->getLines()),
            ], $drafts),
            'one draft per customer and establishment, each holding its notes in their order',
        );

        // The company invoicing the first party alone refuses notes of two customers, as drafting one invoice does.
        $mine = $this->note('BL-2026-00005');
        $yours = $this->note('BL-2026-00006', customer: $other);
        try {
            $this->invoicing->draftInvoices($this->company, [$mine->getId(), $yours->getId()], null, eachParty: false);
            self::fail('notes of two customers made two drafts');
        } catch (InvalidDeliveryNote $refused) {
            self::assertSame('notes_one_customer', $refused->reason);
        }
        self::assertCount(1, $this->invoicing->draftInvoices($this->company, [$mine->getId()], null, eachParty: false), 'the notes of one party make one draft either way');
    }

    private function drafted(Uuid $id): Invoice
    {
        return $this->invoices->ofIdInCompany($id, $this->company->getId()) ?? throw new \LogicException('The draft is kept.');
    }

    /** @param list<DeliveryNoteLineDetails>|null $lines one line of one piece when left out */
    private function note(string $number, ?array $lines = null, DeliveryNoteHeader $header = new DeliveryNoteHeader(), ?Customer $customer = null, ?Establishment $establishment = null, ?Company $company = null): DeliveryNote
    {
        $company ??= $this->company;
        $now = $this->clock->now();
        $note = DeliveryNote::create($company, $establishment ?? $this->establishment($company), $customer ?? ($company === $this->company ? $this->customer : $this->customer($company)), $header, $lines ?? [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62', $company), '10', []),
        ], $now);
        $note->validate($number, new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $now);
        $note->releaseEvents();
        $this->notes->save($note);

        return $note;
    }

    private function customer(Company $company, string $number = 'CLI-0001'): Customer
    {
        $now = $this->clock->now();

        return Customer::create($company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
    }

    private function establishment(Company $company): Establishment
    {
        $default = array_find($this->establishments->ofCompany($company->getId()), static fn (Establishment $e): bool => $e->isDefault());
        self::assertNotNull($default);

        return $default;
    }

    private function unit(string $code, ?Company $company = null): Unit
    {
        $unit = $this->units->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function tax(string $code): TaxComponent
    {
        $tax = $this->taxes->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax;
    }
}
