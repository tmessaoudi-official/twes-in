<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNotePrint;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Application\ListLimits;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Support\KeptNames;
use Symfony\Component\HttpFoundation\Response;

/** An invoice drafted from delivery notes, and the notes it invoices once it is issued. */
final class InvoicesFromDeliveryNotesTest extends ApiTestCase
{
    private const string ABSENT = '0192c3a4-0000-7000-8000-000000000000';

    private Company $company;
    private string $customerId;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customerId = $this->customer('CLI-0001')->getId()->toRfc4122();
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250'), $this->unit('C62'), null, [$this->tax('FODEC')->getId(), $this->tax('TVA19')->getId()], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testAnInvoiceDraftedFromNotesCopiesTheirLinesAndIssuingItInvoicesThem(): void
    {
        $this->signedIn();
        $today = self::dayOf($this->company);
        $first = $this->validatedNote(['customerReference' => 'PO-7', 'lines' => [
            ['productId' => $this->productId, 'quantity' => '2'],
            ['description' => 'Transport', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '30', 'taxComponentIds' => [$this->taxId('TVA19')]],
        ]]);
        $this->postJson($this->notePath($first).'/deliver', ['delivered' => $today.'T00:00']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $second = $this->validatedNote(['customerReference' => 'PO-7', 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        $sources = [...$this->lineIds($first), ...$this->lineIds($second)];

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$second, $first]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->json();
        $id = $this->stringAt($invoice, 'id');
        self::assertSame(['invoice', 'draft', $this->customerId, $this->establishmentId(), $today, 'PO-7'], [$invoice['type'], $invoice['status'], $invoice['customerId'], $invoice['establishmentId'], $invoice['supplyDate'], $invoice['customerReference']]);
        $lines = $this->arrayAt($invoice, 'lines');
        self::assertSame($sources, array_column($lines, 'sourceDeliveryNoteLineId'), 'the notes in the order they were numbered, each line where it came from');
        self::assertSame(['Portable 14"', 'Transport', 'Portable 14"'], array_column($lines, 'description'));
        self::assertSame(['2.000', '1.000', '1.000'], array_column($lines, 'quantity'));
        self::assertSame(['1250.0000', '30.0000', '1250.0000'], array_column($lines, 'unitPriceNet'));
        self::assertSame([[$this->taxId('FODEC'), $this->taxId('TVA19')], [$this->taxId('TVA19')], [$this->taxId('FODEC'), $this->taxId('TVA19')]], array_column($lines, 'taxComponentIds'));
        self::assertSame([null, null, null], array_column($lines, 'discountRate'));
        self::assertSame([$this->taxId('TIMBRE')], $invoice['documentTaxComponentIds'], "the company's default document taxes");
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.created'");
        self::assertIsString($changes);
        self::assertEquals(['deliveryNoteIds' => [$first, $second]], json_decode($changes, true));

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a note already on a draft is not invoiced twice');
        self::assertSame(['notes_on_draft_invoice', []], $this->refusedWholeAs());
        $this->postJson($this->notePath($second).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a note on an invoice is not cancelled');
        self::assertSame(['note_on_draft_invoice', ['reference']], $this->refusedWholeAs());

        $echo = [];
        foreach ($lines as $line) {
            self::assertIsArray($line);
            $echo[] = array_diff_key($line, ['net' => true]);
        }
        $this->sendJson('PUT', $this->invoicePath($id), [...$this->invoiceBody($invoice), 'lines' => $echo, 'notesPrinted' => 'Merci']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame($sources, array_column($this->arrayAt($this->json(), 'lines'), 'sourceDeliveryNoteLineId'), 'a revision echoing the lines keeps where they came from');
        $foreign = $echo;
        $foreign[0]['sourceDeliveryNoteLineId'] = self::ABSENT;
        $this->sendJson('PUT', $this->invoicePath($id), [...$this->invoiceBody($invoice), 'lines' => $foreign]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a line never claims a delivery note line its draft did not carry');
        self::assertStringContainsString('sourceDeliveryNoteLineId', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->invoicePath(), [...$this->invoiceBody($invoice), 'lines' => [$echo[0]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'nor does a new invoice');

        $this->postJson($this->invoicePath($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $number = $this->stringAt($this->json(), 'number');

        foreach ([$first, $second] as $note) {
            $this->getJson($this->notePath($note));
            self::assertSame(['invoiced', $id], [$this->json()['status'], $this->json()['invoicedByInvoiceId']]);
        }
        $invoiced = $this->em()->getConnection()->fetchFirstColumn("SELECT changes::text FROM audit_log WHERE action = 'delivery_note.invoiced' ORDER BY entity_id");
        self::assertCount(2, $invoiced);
        foreach ($invoiced as $entry) {
            self::assertIsString($entry);
            self::assertEquals(['invoiceId' => $id, 'number' => $number], json_decode($entry, true));
        }
        // Invoiced before its goods left, a note records their delivery afterwards, stays invoiced and prints its copy.
        $this->postJson($this->notePath($second).'/deliver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'an invoiced note not yet delivered is delivered');
        $this->getJson($this->notePath($second));
        self::assertSame(['invoiced', $id], [$this->json()['status'], $this->json()['invoicedByInvoiceId']]);
        $receivedBy = $this->json()['receivedBy'];
        self::assertIsArray($receivedBy);
        self::assertSame('Sami', $receivedBy['name'] ?? null);
        self::assertNotNull($this->json()['deliveredAt']);
        $this->client->request('GET', $this->notePath($second).'/pdf/delivered');
        self::assertResponseIsSuccessful('its delivered copy prints');
        $this->postJson($this->notePath($second).'/deliver', []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nor is it delivered twice');
        self::assertSame(['note_delivered_already', ['reference']], $this->refusedWholeAs());
        $this->postJson($this->notePath($first).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoiced note is not cancelled');
        self::assertSame(['note_on_invoice', ['reference', 'invoice']], $this->refusedWholeAs(), 'the issued invoice that carries it, never « a draft »');
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoiced note is not invoiced again');
        self::assertSame(['note_not_invoiceable', ['reference']], $this->refusedWholeAs());

        $this->postJson($this->invoicePath($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([null, null, null], array_column($this->arrayAt($this->json(), 'lines'), 'sourceDeliveryNoteLineId'), 'a credit note invoices no delivery note');
    }

    /** A company may invoice the notes of several customers at once, one draft each, where by default only the first's go. */
    public function testACompanyInvoicingEachCustomerDraftsOneInvoiceForEach(): void
    {
        $otherCustomer = $this->customer('CLI-0002')->getId()->toRfc4122();
        $this->signedIn();
        $first = $this->validatedNote();
        $other = $this->validatedNote(['customerId' => $otherCustomer]);
        $second = $this->validatedNote();
        $chosen = ['deliveryNoteIds' => [$first, $other, $second]];

        $this->postJson($this->checkPath(), $chosen);
        self::assertSame([[null, 'other_customer', null], 1], [array_column($this->arrayAt($this->json(), 'rows'), 'reason'), $this->json()['invoices']], 'by default the first note names the customer');
        $this->postJson($this->eachPath(), $chosen);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['notes_one_customer', []], $this->refusalOf('deliveryNoteIds'), 'as drafting one invoice refuses them');
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice'));

        $this->companyChooses($this->company, 'delivery_note.mixed_customers_invoicing', 'invoice_each');
        $this->postJson($this->checkPath(), $chosen);
        $answer = $this->json();
        self::assertSame([[null, null, null], 2, null, null], [array_column($this->arrayAt($answer, 'rows'), 'reason'), $answer['invoices'], $answer['customerId'], $answer['establishmentId']], 'no customer to find a draft of when two drafts are made');
        $this->postJson($this->eachPath(), $chosen);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $drafts = $this->arrayAt($this->json(), 'invoiceIds');
        self::assertCount(2, $drafts);
        self::assertSame(
            [[$this->customerId, 'draft', 2], [$otherCustomer, 'draft', 1]],
            \array_map(fn (mixed $id): array => [
                $this->em()->getConnection()->fetchOne('SELECT customer_id::text FROM invoice WHERE id = ?', [$id]),
                $this->em()->getConnection()->fetchOne('SELECT status FROM invoice WHERE id = ?', [$id]),
                $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice_line WHERE invoice_id = ?', [$id]),
            ], $drafts),
            "one draft per customer, in the order of each one's first note",
        );
    }

    /** Invoicing several notes at once says first which go on the invoice and why the rest do not. */
    public function testWhatInvoicingSeveralNotesWouldTakeIsCheckedBeforeAndChangesNothing(): void
    {
        // Made before the first request: the test client's kernel reboots between requests.
        $otherCustomer = $this->customer('CLI-0002')->getId()->toRfc4122();
        $this->signedIn();
        $first = $this->validatedNote();
        $held = $this->validatedNote();
        $other = $this->validatedNote(['customerId' => $otherCustomer]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$held]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $draft = $this->stringAt($this->json(), 'id');
        $before = $this->em()->getConnection()->fetchOne('SELECT count(*) FROM audit_log');

        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$other, self::ABSENT, $first, $held, $first]]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $answer = $this->json();
        $rows = $this->arrayAt($answer, 'rows');
        self::assertSame([$other, self::ABSENT, $first, $held], array_column($rows, 'id'), 'each id once, in the order chosen');
        self::assertSame(['included', 'skipped', 'skipped', 'skipped'], array_column($rows, 'outcome'));
        self::assertSame([null, 'not_found', 'other_customer', 'nothing_left'], array_column($rows, 'reason'), 'the first note that can go on it names the customer');
        self::assertSame([1, 3], [$answer['included'], $answer['skipped']]);
        self::assertSame([$otherCustomer, $this->establishmentId()], [$answer['customerId'], $answer['establishmentId']], 'whose invoice the notes that go in make, to find its drafts');
        self::assertIsString(array_column($rows, 'number')[0]);
        self::assertSame([null, 'Carthage Conseil'], [array_column($rows, 'number')[1], array_column($rows, 'customerName')[2]]);
        self::assertSame($before, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM audit_log'), 'a check changes nothing');

        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$other, $first], 'invoiceId' => $draft]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['other_customer', null], array_column($this->arrayAt($this->json(), 'rows'), 'reason'), 'a draft named takes the notes of its customer');

        foreach (['no note' => ['deliveryNoteIds' => []], 'more than the operator lets a selection hold' => ['deliveryNoteIds' => array_fill(0, static::getContainer()->getParameter('app.list_limits')[ListLimits::SELECTION] + 1, self::ABSENT)], 'not an id' => ['deliveryNoteIds' => ['x']], 'an invoice that is not an id' => ['deliveryNoteIds' => [$first], 'invoiceId' => 'x']] as $case => $body) {
            $this->postJson($this->checkPath(), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
        }
        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [self::ABSENT]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([0, null, null], [$this->json()['included'], $this->json()['customerId'], $this->json()['establishmentId']], 'no customer when nothing goes in');
        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$first], 'invoiceId' => self::ABSENT]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'an invoice of no one');
        $this->postJson($this->invoicePath($draft).'/cancel', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$first], 'invoiceId' => $draft]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoice that is no draft any more');
        self::assertSame(['target_not_draft', []], $this->refusedWholeAs(), 'the reason it is said with');
    }

    public function testOnlyWhoMayDraftAnInvoiceChecksAndOnlyWhileBothModulesAreOn(): void
    {
        $mine = $this->persistedValidatedNote($this->company);
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read', 'delivery_note.read', 'delivery_note.write'], 'reader');
        $this->createSales();
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$mine]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'without invoice.write');
        $this->sendJson('POST', '/api/auth/logout');

        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => false]);
        foreach (['delivery_notes', 'invoices'] as $module) {
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => false]);
            self::assertResponseIsSuccessful();
            $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$mine]]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "with $module switched off");
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => true]);
            self::assertResponseIsSuccessful();
        }
        $this->postJson($this->checkPath(), ['deliveryNoteIds' => [$mine]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    /** Invoicing a note reads it, as delivering a quote or an invoice reads that: whoever may not read notes learns nothing of one by invoicing it. */
    public function testWhoeverMayNotReadDeliveryNotesNeitherChecksNorInvoicesOne(): void
    {
        $mine = $this->persistedValidatedNote($this->company);
        $this->signedIn();
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$this->validatedNote()]]);
        $draft = $this->stringAt($this->json(), 'id');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('writer@twes.local', 'password-1234', $company, ['company.read', 'invoice.read', 'invoice.write'], 'writer');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('writer@twes.local', 'password-1234');

        $this->getJson($this->notePath($mine).'/left');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'what is left of a note');
        foreach ([$this->checkPath(), $this->fromNotesPath(), $this->eachPath(), $this->invoicePath($draft).'/delivery-notes'] as $path) {
            $this->postJson($path, ['deliveryNoteIds' => [$mine]]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
        }
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice'), 'nothing was drafted');
    }

    /** docs/SPEC.md § 7: an invoice takes all or part of a note's lines, and the note is invoiced once nothing is left. */
    public function testANoteIsAddedToAnExistingDraftAndBothAreInvoicedOnceItIsIssuedButNeverToAnIssuedInvoice(): void
    {
        $this->signedIn();
        $first = $this->validatedNote(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]);
        $second = $this->validatedNote(['lines' => [['description' => 'Transport', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '30', 'taxComponentIds' => [$this->taxId('TVA19')]]]]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$first]]);
        $id = $this->stringAt($this->json(), 'id');
        $toDraft = $this->invoicePath($id).'/delivery-notes';

        $this->postJson($toDraft, ['deliveryNoteIds' => [$second]]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $invoice = $this->json();
        self::assertSame([$id, 'draft'], [$invoice['id'], $invoice['status']]);
        self::assertSame([...$this->lineIds($first), ...$this->lineIds($second)], array_column($this->arrayAt($invoice, 'lines'), 'sourceDeliveryNoteLineId'), 'the draft\'s own lines first, then the added ones');
        $revised = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.revised'");
        self::assertIsString($revised);
        self::assertEquals(['fields' => ['lines'], 'deliveryNoteIds' => [$second]], json_decode($revised, true));
        $this->postJson($toDraft, ['deliveryNoteIds' => [$second]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'what the draft already took is not added twice');
        self::assertSame(['notes_on_draft_invoice', []], $this->refusedWholeAs());

        $this->postJson($this->invoicePath($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        foreach ([$first, $second] as $note) {
            $this->getJson($this->notePath($note));
            self::assertSame(['invoiced', $id], [$this->json()['status'], $this->json()['invoicedByInvoiceId']]);
        }
        $third = $this->validatedNote();
        $this->postJson($toDraft, ['deliveryNoteIds' => [$third]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an issued invoice is corrected by a credit note, never added to');
        self::assertSame(['invoice_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->getJson($this->invoicePath($id));
        self::assertCount(2, $this->arrayAt($this->json(), 'lines'), 'nothing was added');

        $this->postJson($this->invoicePath($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $creditNote = $this->stringAt($this->json(), 'id');
        $this->postJson($this->fromNotesPath().'/check', ['deliveryNoteIds' => [$third], 'invoiceId' => $creditNote]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a credit note draft is no invoice to add to, as the check says before');
        self::assertStringContainsString('invoiceId', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->invoicePath($creditNote).'/delivery-notes', ['deliveryNoteIds' => [$third]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('invoiceId', (string) $this->client->getResponse()->getContent());
    }

    public function testAddingNotesToADraftNeedsInvoiceWriteTheCompanysOwnInvoiceAndNotesOfItsCustomer(): void
    {
        $this->signedIn();
        // Made before the first request: the kernel reboots between requests and detaches the company.
        $other = $this->customer('CLI-0002')->getId()->toRfc4122();
        $first = $this->validatedNote();
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$first]]);
        $id = $this->stringAt($this->json(), 'id');
        $foreign = $this->validatedNote(['customerId' => $other]);

        $this->postJson($this->invoicePath($id).'/delivery-notes', ['deliveryNoteIds' => [$foreign]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a note of another customer');
        self::assertStringContainsString('invoiceId', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->invoicePath($id).'/delivery-notes', ['deliveryNoteIds' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'no note at all');
        $this->postJson($this->invoicePath(self::ABSENT).'/delivery-notes', ['deliveryNoteIds' => [$this->validatedNote()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'an invoice that does not exist');

        $globex = $this->createCompany('Globex');
        $this->createUser('globex@twes.local', 'password-1234', $globex, ['invoice.read', 'invoice.write', 'delivery_note.read'], 'member');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('globex@twes.local', 'password-1234');
        $this->postJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$id.'/delivery-notes', ['deliveryNoteIds' => [$first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s invoice');
    }

    public function testAnInvoiceTakesPartOfANoteAndTheNoteIsInvoicedOnceNothingIsLeft(): void
    {
        $this->signedIn();
        $note = $this->validatedNote(['lines' => [
            ['productId' => $this->productId, 'quantity' => '10'],
            ['description' => 'Transport', 'quantity' => '4', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '30', 'taxComponentIds' => []],
        ]]);
        [$goods, $transport] = $this->lineIds($note);

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => '6', $transport => '4']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->json();
        self::assertSame(['6.000', '4.000'], array_column($this->arrayAt($first, 'lines'), 'quantity'));
        self::assertSame([$goods, $transport], array_column($this->arrayAt($first, 'lines'), 'sourceDeliveryNoteLineId'));

        $this->getJson($this->notePath($note).'/left');
        self::assertResponseIsSuccessful();
        self::assertSame(
            [[$goods, '10.000', '6.000', '4.000'], [$transport, '4.000', '4.000', '0.000']],
            \array_map(null, array_column($this->arrayAt($this->json(), 'lines'), 'lineId'), array_column($this->arrayAt($this->json(), 'lines'), 'quantity'), array_column($this->arrayAt($this->json(), 'lines'), 'invoiced'), array_column($this->arrayAt($this->json(), 'lines'), 'left')),
            'what a draft holds is already taken',
        );

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => '7']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'only 4 are left: what a draft already holds is not offered again');
        self::assertSame(['left_to_invoice', ['quantity' => '4']], $this->refusalOf("quantities[$goods]"), 'in the decimals its unit counts in');
        foreach (['1e3', '1.', '.5', '+1', 'abc'] as $typed) {
            $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => $typed]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertSame(['invalid_quantity', []], $this->refusalOf("quantities[$goods]"), $typed);
        }
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [self::ABSENT => '1']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a quantity names a line of the notes asked for');
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => '0']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a quantity is more than nothing');
        foreach (['.5', '5.', '05', '05.5', '1e1', ' ', 'deux'] as $typed) {
            $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => $typed]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertSame(['invalid_quantity', []], $this->refusalOf("quantities[$goods]"), 'what is not a quantity is said beside its line: '.$typed);
        }

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'with no quantities, what is left of every line');
        $second = $this->json();
        self::assertSame(['4.000'], array_column($this->arrayAt($second, 'lines'), 'quantity'), 'the transport is fully on the first draft, so it is not on this one');
        self::assertSame([$goods], array_column($this->arrayAt($second, 'lines'), 'sourceDeliveryNoteLineId'));

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nothing is left to invoice');
        self::assertSame(['notes_on_draft_invoice', []], $this->refusedWholeAs(), 'the two drafts hold all of it');

        $this->postJson($this->invoicePath($this->stringAt($first, 'id')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->getJson($this->notePath($note));
        self::assertSame([null, 'validated'], [$this->json()['invoicedByInvoiceId'], $this->json()['status']], 'part of it is still to invoice');

        $this->postJson($this->invoicePath($this->stringAt($second, 'id')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->getJson($this->notePath($note));
        self::assertSame(['invoiced', $this->stringAt($second, 'id')], [$this->json()['status'], $this->json()['invoicedByInvoiceId']], 'invoiced by the invoice that took the last of it');
    }

    /**
     * A note names every invoice that carries it, so it links to them: drafts included, a cancelled one left out, the
     * oldest first, each with its number once issued and its status. A list page names them as the note's own read does.
     */
    public function testANoteNamesTheInvoicesCarryingItDraftsIncludedAndCancelledOnesLeftOut(): void
    {
        $this->signedIn();
        $note = $this->validatedNote(['lines' => [
            ['productId' => $this->productId, 'quantity' => '10'],
            ['description' => 'Transport', 'quantity' => '4', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '30', 'taxComponentIds' => []],
        ]]);
        [$goods, $transport] = $this->lineIds($note);
        $this->getJson($this->notePath($note));
        self::assertSame([], $this->json()['invoices'], 'a note no invoice carries names none');

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => '2']]);
        $cancelled = $this->stringAt($this->json(), 'id');
        $this->postJson($this->invoicePath($cancelled).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$transport => '4']]);
        $issued = $this->stringAt($this->json(), 'id');
        $this->postJson($this->invoicePath($issued).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $number = $this->stringAt($this->json(), 'number');
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        $draft = $this->stringAt($this->json(), 'id');
        $expected = [
            ['invoiceId' => $issued, 'number' => $number, 'status' => 'issued'],
            ['invoiceId' => $draft, 'number' => null, 'status' => 'draft'],
        ];

        $this->getJson($this->notePath($note));
        self::assertResponseIsSuccessful();
        self::assertSame($expected, $this->json()['invoices']);
        self::assertNotContains($cancelled, array_column($expected, 'invoiceId'));

        $other = $this->validatedNote();
        $this->getJson($this->notePath());
        self::assertResponseIsSuccessful();
        $rows = array_column($this->jsonList(), 'invoices', 'id');
        self::assertSame($expected, $rows[$note] ?? null, 'a list page names them too');
        self::assertSame([], $rows[$other] ?? null, 'and only on the note they carry');

        // The invoices are told only to whoever may open them, as costs are: a number and a status are an invoice's.
        foreach (['accounting_export', 'recurring', 'invoices'] as $module) {
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => false]);
            self::assertResponseIsSuccessful($module);
        }
        $this->getJson($this->notePath($note));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['invoices'], 'with the invoices switched off there is none to open');
        $this->getJson($this->notePath());
        self::assertSame([], array_column($this->jsonList(), 'invoices', 'id')[$note] ?? null, 'nor on a list page');
        foreach (['invoices', 'recurring', 'accounting_export'] as $module) {
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => true]);
            self::assertResponseIsSuccessful($module);
        }

        $this->createUser('clerk@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('no company'), ['delivery_note.read', 'company.read'], 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->getJson($this->notePath($note));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['invoices'], 'who may not read invoices is not told of them');
        $this->getJson($this->notePath());
        self::assertSame([], array_column($this->jsonList(), 'invoices', 'id')[$note] ?? null, 'nor on a list page');
    }

    /**
     * An invoice names the delivery notes its lines come from, so it links back to them: each once, by number, on its
     * own read, on a list page and on what an action answers, and only to whoever may open them.
     */
    public function testAnInvoiceNamesTheDeliveryNotesItsLinesComeFrom(): void
    {
        $this->signedIn();
        $first = $this->validatedNote(['lines' => [
            ['productId' => $this->productId, 'quantity' => '2'],
            ['description' => 'Transport', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '30', 'taxComponentIds' => []],
        ]]);
        $second = $this->validatedNote();
        $numbers = [];
        foreach ([$first, $second] as $note) {
            $this->getJson($this->notePath($note));
            $numbers[$note] = $this->stringAt($this->json(), 'number');
        }
        $expected = [
            ['deliveryNoteId' => $first, 'number' => $numbers[$first]],
            ['deliveryNoteId' => $second, 'number' => $numbers[$second]],
        ];

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$second, $first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $draft = $this->json();
        $invoice = $this->stringAt($draft, 'id');
        self::assertSame($expected, $draft['deliveryNotes'], 'the draft made names them, each once, by number');
        $this->getJson($this->invoicePath($invoice));
        self::assertSame($expected, $this->json()['deliveryNotes']);
        $this->postJson($this->invoicePath($invoice).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame($expected, $this->json()['deliveryNotes'], 'what an action answers names them too');
        $this->getJson($this->invoicePath());
        $rows = array_column($this->jsonList(), 'deliveryNotes', 'id');
        self::assertSame($expected, $rows[$invoice] ?? null, 'and a list page');

        $this->postJson($this->invoicePath(), [
            'customerId' => $this->stringAt($draft, 'customerId'),
            'establishmentId' => $this->stringAt($draft, 'establishmentId'),
            'lines' => [['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10', 'taxComponentIds' => []]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $this->json()['deliveryNotes'], 'an invoice of no note names none');

        $this->sendJson('PUT', $this->companyPath().'/modules/delivery_notes', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->invoicePath($invoice));
        self::assertSame([], $this->json()['deliveryNotes'], 'with the delivery notes switched off there is none to open');
        $this->sendJson('PUT', $this->companyPath().'/modules/delivery_notes', ['enabled' => true]);
        self::assertResponseIsSuccessful();

        $this->createUser('ledger@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('no company'), ['invoice.read', 'company.read'], 'ledger');
        $this->login('ledger@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->getJson($this->invoicePath($invoice));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['deliveryNotes'], 'who may not read delivery notes is not told of them');
        $this->getJson($this->invoicePath());
        self::assertSame([], array_column($this->jsonList(), 'deliveryNotes', 'id')[$invoice] ?? null, 'nor on a list page');
    }

    /** The notes a page of invoices names are read once for the page, whatever its rows (audit PF-07). */
    public function testAPageOfInvoicesFromNotesCostsTheSameStatementsWhateverTheRowsItHolds(): void
    {
        $this->signedIn();
        foreach (range(1, 6) as $n) {
            $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$this->validatedNote()]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $this->em()->clear();

        $statements = [1 => $this->statementsForAPageOf($this->invoicePath(), 1), 6 => $this->statementsForAPageOf($this->invoicePath(), 6)];

        self::assertSame($statements[1], $statements[6], 'six rows cost what one does');
        self::assertSame(6, \count(array_filter(array_column($this->jsonList(), 'deliveryNotes'))), 'each row names its note');
    }

    /**
     * A draft's line taken from a delivery note stays that line (docs/SPEC.md § 7, audit 2026-10-06 A-16): revising it
     * cannot invoice more than the note line has left, counting the company's other invoices that are not cancelled, nor
     * turn it into another product.
     */
    public function testRevisingADraftCannotInvoiceMoreOfANoteLineThanIsLeftNorChangeItsProduct(): void
    {
        $this->signedIn();
        $note = $this->validatedNote(['lines' => [['productId' => $this->productId, 'quantity' => '10']]]);
        [$goods] = $this->lineIds($note);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note], 'quantities' => [$goods => '6']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->json();
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'the other four on a second draft');
        $this->getJson($this->invoicePath($this->stringAt($first, 'id')));
        $read = $this->arrayAt($this->json(), 'lines')[0];
        self::assertIsArray($read);
        self::assertSame('6.000', $read['sourceLeft'] ?? null, 'the screen is told the most the line may take, its own six included');
        $line = $this->arrayAt($first, 'lines')[0];
        self::assertIsArray($line);
        $line = array_diff_key($line, ['net' => true]);
        $revise = fn (array $lines) => $this->sendJson('PUT', $this->invoicePath($this->stringAt($first, 'id')), [...$this->invoiceBody($first), 'lines' => $lines]);

        $revise([[...$line, 'quantity' => '7']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'four of the ten are on the other draft');
        self::assertStringContainsString('lines[0].quantity', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('6.000', (string) $this->client->getResponse()->getContent());
        self::assertSame(['left_to_invoice', ['quantity' => '6']], $this->refusalOf('lines[0].quantity'), 'in the decimals its unit counts in');
        $other = Product::create($this->em()->find(Company::class, $this->company->getId()) ?? self::fail('no company'), 'ART-002', new ProductDetails('Souris', null, ProductKind::Goods, '20'), $this->unit('C62'), null, [], self::heldNow());
        $this->em()->persist($other);
        $this->em()->flush();
        $revise([[...$line, 'productId' => $other->getId()->toRfc4122()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a note line keeps its product');
        self::assertStringContainsString('lines[0].productId', (string) $this->client->getResponse()->getContent());

        foreach ([['05', 'invalid_quantity'], [' 7 ', 'left_to_invoice']] as [$typed, $reason]) {
            $revise([[...$line, 'quantity' => $typed]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertSame($reason, $this->refusalOf('lines[0].quantity')[0], 'read as the line keeps it: '.$typed);
        }

        $revise([[...$line, 'quantity' => '5']]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'less is always fine');
        $answered = $this->arrayAt($this->json(), 'lines')[0];
        self::assertIsArray($answered);
        self::assertSame('6.000', $answered['sourceLeft'] ?? null, 'the revision answers it too, so the screen keeps its cap after a save');
        $revise([[...$line, 'quantity' => '6']]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'its own six are its own, not taken twice');
    }

    /** The figures shown while the draft is typed are asked for outside any save, so its notes are read and never held. */
    public function testADraftOfNotesIsWorkedOutWhileItIsTypedAndRefusedAsASaveWouldBe(): void
    {
        $this->signedIn();
        $note = $this->validatedNote(['lines' => [['productId' => $this->productId, 'quantity' => '10']]]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $draft = $this->json();
        $line = $this->arrayAt($draft, 'lines')[0];
        self::assertIsArray($line);
        $line = array_diff_key($line, ['net' => true]);
        $preview = fn (string $quantity) => $this->postJson($this->invoicePath($this->stringAt($draft, 'id')).'/preview', [...$this->invoiceBody($draft), 'lines' => [[...$line, 'quantity' => $quantity]]]);

        $preview('10');
        self::assertResponseIsSuccessful();
        self::assertSame($draft['subtotalNet'], $this->json()['subtotalNet'] ?? null, 'the figures the draft holds');

        $preview('11');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['left_to_invoice', ['quantity' => '10']], $this->refusalOf('lines[0].quantity'));
    }

    public function testADraftPutBackFromTheBinIsRefusedAtIssueWhenItsNoteWasInvoicedOrCancelledMeanwhile(): void
    {
        $this->signedIn();
        $note = $this->validatedNote(['lines' => [['productId' => $this->productId, 'quantity' => '10']]]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $restored = $this->stringAt($this->json(), 'id');
        $removal = $this->removed($restored);
        // With the first draft in the bin, the ten are free again: a second draft takes them and is issued.
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->invoicePath($this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->companyPath().'/record-removals/'.$removal.'/restore', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->notePath($note).'/left');
        self::assertSame(['0.000'], array_column($this->arrayAt($this->json(), 'lines'), 'left'), 'twenty on invoices of the ten delivered leave nothing, never less than nothing');

        $this->postJson($this->invoicePath($restored).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the same ten units are never invoiced twice');
        $refusal = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('lines[0].quantity', $refusal);
        self::assertStringContainsString('0.000', $refusal);
        self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM invoice WHERE id = ?', [$restored]), 'refused before the series: no number spent');

        $cancelled = $this->validatedNote(['lines' => [['productId' => $this->productId, 'quantity' => '4']]]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$cancelled]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $stale = $this->stringAt($this->json(), 'id');
        $removal = $this->removed($stale);
        $this->postJson($this->notePath($cancelled).'/cancel', null);
        self::assertResponseIsSuccessful('nothing carries the note while its draft is in the bin');
        $this->postJson($this->companyPath().'/record-removals/'.$removal.'/restore', null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->invoicePath($stale).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'goods back on the shelf are not invoiced');
        self::assertStringContainsString('lines[0].sourceDeliveryNoteLineId', (string) $this->client->getResponse()->getContent());
    }

    public function testADraftInvoicingNotesStaysWithTheirCustomerAndEstablishmentUntilItInvoicesNoneOfThem(): void
    {
        // Moved to another customer, one customer's delivered goods were invoiced to another, and the note marked invoiced;
        // moved to another establishment, what one place delivered is numbered in another's series.
        $other = $this->customer('CLI-0002')->getId()->toRfc4122();
        $sfax = Establishment::create($this->company, 'SFAX', 'Sfax', false, self::heldNow());
        $this->em()->persist($sfax);
        $this->em()->flush();
        $this->signedIn();
        $note = $this->validatedNote();
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $draft = $this->json();
        $path = $this->invoicePath($this->stringAt($draft, 'id'));

        $this->sendJson('PUT', $path, ['customerId' => $other] + $this->invoiceBody($draft));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['notes_keep_customer', []], $this->refusalOf('customerId'));
        $this->sendJson('PUT', $path, ['establishmentId' => $sfax->getId()->toRfc4122()] + $this->invoiceBody($draft));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['notes_keep_establishment', []], $this->refusalOf('establishmentId'));

        $line = $this->arrayAt($draft, 'lines')[0];
        self::assertIsArray($line);
        foreach (['1e3', '1.', 'abc'] as $typed) {
            $this->sendJson('PUT', $path, ['lines' => [[...array_diff_key($line, ['net' => true]), 'quantity' => $typed]]] + $this->invoiceBody($draft));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertNotSame('', $this->refusalOf('lines[0].quantity')[0], $typed);
        }
        $this->sendJson('PUT', $path, ['customerId' => $other, 'establishmentId' => $sfax->getId()->toRfc4122(), 'lines' => [[...array_diff_key($line, ['net' => true, 'sourceDeliveryNoteLineId' => true]), 'description' => 'Écrite à la main']]] + $this->invoiceBody($draft));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'once no line invoices a note, the draft is anybody\'s');
    }

    public function testAnInvoiceDraftedFromNotesNamesTheLotEachLineHandedOverAndARevisionKeepsIt(): void
    {
        // The lot handed over is the lot invoiced.
        $this->signedIn();
        $product = $this->em()->find(Product::class, $this->productId);
        self::assertNotNull($product);
        $product->track(ProductTracking::Serial, self::heldNow());
        $this->em()->flush();
        $note = $this->validatedNote(['lines' => [
            ['productId' => $this->productId, 'quantity' => '1', 'lotCode' => 'SN-7'],
            ['productId' => $this->productId, 'quantity' => '1'],
        ]]);

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->json();
        $lines = $this->arrayAt($invoice, 'lines');
        self::assertSame(['SN-7', null], array_column($lines, 'lotCode'));
        self::assertSame(['serial', 'serial'], array_column($lines, 'productTracking'));

        $echo = \array_map(static fn (mixed $line): array => array_diff_key(\is_array($line) ? $line : [], ['net' => true]), $lines);
        $this->sendJson('PUT', $this->invoicePath($this->stringAt($invoice, 'id')), [...$this->invoiceBody($invoice), 'lines' => $echo]);
        self::assertResponseIsSuccessful();
        self::assertSame(['SN-7', null], array_column($this->arrayAt($this->json(), 'lines'), 'lotCode'), 'what was read is saved back as it was');
    }

    public function testACancelledDraftFreesItsNotesAndWhatCannotBeInvoicedIsRefused(): void
    {
        $other = $this->customer('CLI-0002')->getId()->toRfc4122();
        $this->signedIn();
        $note = $this->validatedNote();

        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->invoicePath($this->stringAt($this->json(), 'id')).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a cancelled draft strands no note');
        $this->postJson($this->notePath($note).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->postJson($this->notePath(), $this->note(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$draft]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft note is not invoiced');
        self::assertSame(['note_draft_not_invoiceable', []], $this->refusedWholeAs(), 'a draft has no number to be named by');
        $cancelled = $this->validatedNote();
        $this->postJson($this->notePath($cancelled).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$cancelled]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a cancelled note is not invoiced');
        self::assertSame(['note_not_invoiceable', ['reference']], $this->refusedWholeAs());

        $mine = $this->validatedNote();
        $theirs = $this->validatedNote(['customerId' => $other]);
        foreach ([
            'notes of two customers' => [$mine, $theirs],
            'no note' => [],
            'a note named twice' => [$mine, $mine],
            'a note of no one' => [self::ABSENT],
            'not an id' => ['not-a-uuid'],
        ] as $case => $ids) {
            $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => $ids]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertStringContainsString('deliveryNoteIds', (string) $this->client->getResponse()->getContent(), $case);
        }
    }

    public function testInvoicingNotesNeedsInvoiceWriteBothModulesAndTheCompanysOwnNotes(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $theirs = $this->persistedValidatedNote($globex);
        $mine = $this->persistedValidatedNote($this->company);

        // Both users exist before the first request: the test client's kernel reboots between requests.
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read', 'delivery_note.read', 'delivery_note.write'], 'reader');
        $this->createSales();
        $this->login('reader@twes.local', 'password-1234');
        // Drafting one invoice and drafting one for each party are refused alike.
        foreach ([$this->fromNotesPath(), $this->eachPath()] as $path) {
            $this->postJson($path, ['deliveryNoteIds' => [$mine]]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "without invoice.write, at $path");
        }
        $this->sendJson('POST', '/api/auth/logout');

        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        foreach (['', '/each'] as $each) {
            $this->postJson($this->fromNotesPath().$each, ['deliveryNoteIds' => [$theirs]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, "another company's note is no note of this one, at from-delivery-notes$each");
            self::assertStringContainsString('deliveryNoteIds', (string) $this->client->getResponse()->getContent(), 'refused as a note of no one, not by what drafting it would break later');
            $this->postJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/from-delivery-notes'.$each, ['deliveryNoteIds' => [$theirs]]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        // The accountant's files and the recurring invoices need the invoices: off while invoices are switched off, so invoices may be.
        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => false]);
        foreach (['delivery_notes', 'invoices'] as $module) {
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => false]);
            self::assertResponseIsSuccessful();
            foreach ([$this->fromNotesPath(), $this->eachPath()] as $path) {
                $this->postJson($path, ['deliveryNoteIds' => [$mine]]);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "with $module switched off, at $path");
            }
            $this->sendJson('PUT', $this->companyPath().'/modules/'.$module, ['enabled' => true]);
            self::assertResponseIsSuccessful();
        }
        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => true]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => true]);
        $this->postJson($this->fromNotesPath(), ['deliveryNoteIds' => [$mine]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /**
     * A note drafted and validated through the API; its id.
     *
     * @param array<string, mixed> $changes
     */
    private function validatedNote(array $changes = []): string
    {
        $this->postJson($this->notePath(), $this->note(['lines' => [['productId' => $this->productId, 'quantity' => '1']], ...$changes]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->notePath($id).'/validate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    private function persistedValidatedNote(Company $company): string
    {
        $establishment = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($company->getId())[0];
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $now = self::heldNow();
        $note = DeliveryNote::create($company, $establishment, $this->customer('CLI-'.substr($company->getId()->toRfc4122(), -4), $company), new DeliveryNoteHeader(), [new DeliveryNoteLineDetails(null, 'Pièce', '1', $unit, '10', [])], $now);
        $note->validate('BL-'.substr($company->getId()->toRfc4122(), -6), $now, new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $now);
        $note->releaseEvents();
        $this->em()->persist($note);
        self::inATransaction(fn () => $this->em()->flush());

        return $note->getId()->toRfc4122();
    }

    /** @return list<string> the note's line ids, in order */
    private function lineIds(string $noteId): array
    {
        $ids = $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM delivery_note_line WHERE delivery_note_id = ? ORDER BY position', [$noteId]);

        return \array_map(static fn (mixed $id): string => \is_string($id) ? $id : '', $ids);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function note(array $changes = []): array
    {
        return [...[
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'deliveryDate' => null,
            'deliveryAddressLine1' => null,
            'deliveryAddressLine2' => null,
            'deliveryPostalCode' => null,
            'deliveryCity' => null,
            'deliveryCountryCode' => null,
            'customerReference' => null,
            'remarksPrinted' => null,
            'notesInternal' => null,
            'lines' => [],
        ], ...$changes];
    }

    /**
     * The writable fields of an invoice as it was read.
     *
     * @param array<string, mixed> $invoice
     *
     * @return array<string, mixed>
     */
    private function invoiceBody(array $invoice): array
    {
        return [...array_intersect_key($invoice, array_flip(['customerId', 'establishmentId', 'supplyDate', 'paymentTermsDays', 'customerReference', 'notesPrinted', 'notesInternal', 'discountAmount', 'documentTaxComponentIds', 'lines'])), 'version' => $this->storedVersion('invoice', $this->stringAt($invoice, 'id'))];
    }

    private function customer(string $number, ?Company $company = null): Customer
    {
        $taxRegime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($taxRegime);
        $customer = Customer::create($company ?? $this->company, $number, self::aTunisianBusiness('Carthage Conseil'), null, $taxRegime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function unit(string $code): \App\Fiscal\Domain\Model\Unit
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function unitId(string $code): string
    {
        return $this->unit($code)->getId()->toRfc4122();
    }

    private function tax(string $code): \App\Fiscal\Domain\Model\TaxComponent
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax;
    }

    private function taxId(string $code): string
    {
        return $this->tax($code)->getId()->toRfc4122();
    }

    private function establishmentId(): string
    {
        return static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
    }

    private function signedIn(): void
    {
        $this->createSales();
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function createSales(): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, [
            'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate',
            'invoice.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'invoice.credit',
            'company.read', 'company.settings',
        ], 'member');
    }

    /** Deletes the draft, kept in « Récemment supprimés »; the removal's id. */
    private function removed(string $draft): string
    {
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'invoice', 'ids' => [$draft]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function fromNotesPath(): string
    {
        return $this->companyPath().'/invoices/from-delivery-notes';
    }

    private function eachPath(): string
    {
        return $this->fromNotesPath().'/each';
    }

    private function checkPath(): string
    {
        return $this->fromNotesPath().'/check';
    }

    private function invoicePath(?string $id = null): string
    {
        return $this->companyPath().'/invoices'.(null === $id ? '' : '/'.$id);
    }

    private function notePath(?string $id = null): string
    {
        return $this->companyPath().'/delivery-notes'.(null === $id ? '' : '/'.$id);
    }
}
