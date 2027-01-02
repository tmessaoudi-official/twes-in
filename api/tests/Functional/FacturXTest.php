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
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Application\Print\PrintInvoice;
use App\Module\Invoices\Infrastructure\Scheduler\StoreMissingInvoicePdfsEveryQuarterHour;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\MissingPdfsStored;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Pdf\GotenbergFacturXPdf;
use App\Shared\Infrastructure\Pdf\GotenbergPdfRenderer;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\FakeFacturXPdf;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\RefusedFlush;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/**
 * An issued French invoice or credit note as its Factur-X file: the EN 16931 CII XML alone,
 * or embedded in the invoice's PDF as PDF/A-3. Read with invoice.read, within the company.
 */
final class FacturXTest extends ApiTestCase
{
    private Company $company;
    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->frenchCompany('Atelier Durand');
        $this->company->reviseProfile(new CompanyProfile(
            legalName: 'Atelier Durand SARL',
            identifiers: ['siren' => '732829320', 'siret' => '73282932000074', 'vat_number' => 'FR44732829320'],
            addressLine1: '12 rue des Forges',
            postalCode: '69007',
            city: 'Lyon',
            iban: 'FR7630006000011234567890189',
            bic: 'AGRIFRPP',
        ), self::heldNow());
        $this->em()->flush();
        // A French invoice states its late payment penalties' rate, or it is not issued (FrenchMentionsTest).
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->company), 'document.late_payment_rate', SettingLevel::Company, 'trois fois le taux d’intérêt légal', null);
        $this->customerId = $this->customer($this->company, 'standard', ['siren' => '542065479', 'vat_number' => 'FR82542065479'])->getId()->toRfc4122();
    }

    /** Every screen reads which e-invoice formats the company's invoices are written in from the session: its preset's. */
    public function testTheSessionSaysTheFormatsItsCountrysInvoicesAreWrittenIn(): void
    {
        $this->signedIn();
        $this->client->request('GET', '/api/auth/me');
        self::assertSame(['factur_x'], $this->section($this->json(), 'company')['eInvoicingFormats'] ?? null);

        $tunisian = new Company('Carthage', 'TN', 'TND', 'fr', 'Africa/Tunis', self::heldNow());
        $this->em()->persist($tunisian);
        $this->em()->flush();
        $this->createUser('tunis@twes.local', 'password-1234', $tunisian, ['invoice.read'], 'member');
        $this->login('tunis@twes.local', 'password-1234');
        $this->client->request('GET', '/api/auth/me');
        self::assertSame([], $this->section($this->json(), 'company')['eInvoicingFormats'] ?? null);
    }

    public function testAnIssuedInvoiceAnswersItsCrossIndustryInvoice(): void
    {
        $this->signedIn();
        $id = $this->issued([
            'supplyDate' => '2026-09-14',
            'customerReference' => 'PO-77',
            'discountAmount' => '20',
            'lines' => [
                $this->line('Arbre usiné', '3', 'C62', '100', 'TVA20', '10'),
                $this->line('Main-d\'œuvre', '2', 'HUR', '45.5', 'TVA5_5'),
                $this->line('Graisse', '1', 'C62', '19.99', 'TVA10'),
            ],
        ]);
        $number = $this->stringAt($this->json(), 'number');

        $this->client->request('GET', $this->path($id).'/factur-x.xml');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/xml', $response->headers->get('content-type'));
        self::assertSame('attachment; filename='.$number.'.xml', $response->headers->get('content-disposition'));
        $xml = (string) $response->getContent();
        $read = self::xpath($xml);
        self::assertSame(['urn:cen.eu:en16931:2017', '380', $number, '20260914', 'PO-77'], [
            $read->evaluate('string(//rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID)'),
            $read->evaluate('string(//rsm:ExchangedDocument/ram:TypeCode)'),
            $read->evaluate('string(//rsm:ExchangedDocument/ram:ID)'),
            $read->evaluate('string(//ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString)'),
            $read->evaluate('string(//ram:BuyerReference)'),
        ]);
        self::assertSame(['732829320', 'FR44732829320', 'FR82542065479', 'FR7630006000011234567890189'], [
            $read->evaluate('string(//ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:ID[@schemeID="0002"])'),
            $read->evaluate('string(//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"])'),
            $read->evaluate('string(//ram:BuyerTradeParty/ram:SpecifiedTaxRegistration/ram:ID)'),
            $read->evaluate('string(//ram:PayeePartyCreditorFinancialAccount/ram:IBANID)'),
        ]);
        self::assertSame(['270.00', '91.00', '19.99'], self::strings($read, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'));
        self::assertSame(['30.00'], self::strings($read, '//ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeAllowanceCharge/ram:ActualAmount'));
        self::assertSame(['14.17', '4.78', '1.05'], self::strings($read, '//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge/ram:ActualAmount'));
        self::assertSame(['255.83', '86.22', '18.94'], self::strings($read, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount'));
        self::assertSame(['380.99', '20.00', '360.99', '57.80', '418.79', '418.79'], self::strings($read, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/*'));
        self::assertValidIfTheSchemaIsGiven($xml);

        $this->client->request('GET', $this->path($id).'/factur-x.xml');
        self::assertSame($xml, (string) $this->client->getResponse()->getContent(), 'the same document is written byte for byte the same');
    }

    public function testACreditNoteAnswersA381NamingItsInvoice(): void
    {
        $this->signedIn();
        $invoiceId = $this->issued(['lines' => [$this->line('Réglage du tour', '2', 'C62', '150', 'TVA20')]]);
        $invoiceNumber = $this->stringAt($this->json(), 'number');
        $invoiceDate = str_replace('-', '', $this->stringAt($this->json(), 'issueDate'));
        $this->postJson($this->path($invoiceId).'/credit-notes', ['creditNoteReason' => 'Pièce défectueuse']);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $this->client->request('GET', $this->path($creditId).'/factur-x.xml');

        self::assertResponseIsSuccessful();
        $xml = (string) $this->client->getResponse()->getContent();
        $read = self::xpath($xml);
        self::assertSame(['381', 'Pièce défectueuse', $invoiceNumber, $invoiceDate], [
            $read->evaluate('string(//rsm:ExchangedDocument/ram:TypeCode)'),
            $read->evaluate('string(//rsm:ExchangedDocument/ram:IncludedNote/ram:Content)'),
            $read->evaluate('string(//ram:InvoiceReferencedDocument/ram:IssuerAssignedID)'),
            $read->evaluate('string(//ram:InvoiceReferencedDocument/ram:FormattedIssueDateTime/qdt:DateTimeString)'),
        ]);
        self::assertSame(['300.00', '300.00', '60.00', '360.00', '360.00'], self::strings($read, '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/*'), 'a credit note\'s amounts are positive');
        self::assertValidIfTheSchemaIsGiven($xml);
    }

    /**
     * The VAT a deposit charged is given back as charged, and the credit note completing an invoice gives back what the
     * others left of its VAT: a cent away from the rate times the base, which EN 16931 allows and the file keeps.
     */
    public function testAFinalInvoiceAndACompletingCreditNoteAreWrittenWithTheVatTheyCharge(): void
    {
        $this->signedIn();
        $quotes = '/api/companies/'.$this->company->getId()->toRfc4122().'/quotes';
        $this->postJson($quotes, ['customerId' => $this->customerId, 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [$this->line('Tour CNC', '1', 'C62', '100.03', 'TVA20')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $quote = $quotes.'/'.$this->stringAt($this->json(), 'id');
        foreach (['/send' => null, '/accept' => ['answeredOn' => null], '/deposit-invoices' => ['depositPercentage' => '30', 'depositAmount' => null]] as $step => $body) {
            $this->postJson($quote.$step, $body);
            self::assertResponseIsSuccessful($step);
        }
        $depositId = $this->em()->getConnection()->fetchOne('SELECT id::text FROM invoice WHERE company_id = ? AND deposit', [$this->company->getId()->toRfc4122()]);
        self::assertIsString($depositId);
        $this->issueAsServices($depositId);
        $this->postJson($quote.'/invoice', null);
        self::assertResponseIsSuccessful();
        $finalId = $this->stringAt($this->json(), 'invoiceId');
        $this->issueAsServices($finalId);
        self::assertSame(['70.02', '14.01'], $this->vatWritten($finalId));

        $invoiceId = $this->issued(['lines' => array_fill(0, 3, $this->line('Réglage', '1', 'C62', '3.33', 'TVA20'))]);
        $written = [];
        foreach ([0, 1, 2] as $line) {
            $this->postJson($this->path($invoiceId).'/credit-notes', ['creditNoteReason' => 'Retour']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $credit = $this->json();
            $creditId = $this->stringAt($credit, 'id');
            self::assertIsArray($credit['lines']);
            $this->saved($credit, ['lines' => \array_slice($credit['lines'], $line, 1)]);
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            $written[] = $this->vatWritten($creditId);
        }
        self::assertSame([['3.33', '0.67'], ['3.33', '0.67'], ['3.33', '0.66']], $written);
    }

    /** @return list<string> the VAT base and the VAT of the document's Factur-X */
    private function vatWritten(string $id): array
    {
        $this->client->request('GET', $this->path($id).'/factur-x.xml');
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $xml = (string) $this->client->getResponse()->getContent();
        self::assertValidIfTheSchemaIsGiven($xml);
        $read = self::xpath($xml);

        return [...self::strings($read, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount'), ...self::strings($read, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount')];
    }

    /** What is made from a quote says what its operations are before it is issued, as its lines name no product. */
    private function issueAsServices(string $id): void
    {
        $this->getJson($this->path($id));
        $this->saved($this->json(), ['operationCategory' => 'services']);
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $changes
     */
    private function saved(array $draft, array $changes): void
    {
        $body = [...array_intersect_key($draft, array_flip(['customerId', 'establishmentId', 'supplyDate', 'paymentTermsDays', 'customerReference', 'notesPrinted', 'notesInternal', 'discountAmount', 'operationCategory', 'documentTaxComponentIds', 'lines', 'version'])), ...$changes];
        self::assertIsArray($body['lines']);
        $body['lines'] = \array_map(static fn (mixed $line): array => \is_array($line) ? array_intersect_key($line, array_flip(['productId', 'description', 'quantity', 'unitId', 'unitPriceNet', 'discountRate', 'taxComponentIds', 'deductsInvoiceId', 'creditedLineId'])) : [], $body['lines']);
        $this->sendJson('PUT', $this->path($this->stringAt($draft, 'id')), $body);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    public function testADocumentLackingWhatEn16931AsksForAnswersEveryGapAndADraftIsNotAnInvoiceYet(): void
    {
        $this->signedIn();
        $this->postJson($this->path(), $this->invoice(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]));
        $draftId = $this->stringAt($this->json(), 'id');

        $this->client->request('GET', $this->path($draftId).'/factur-x.xml');

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['not_issued', ['status' => 'draft']], [$this->json()['code'], $this->json()['params']]);
        $this->client->request('GET', $this->path($draftId).'/factur-x.pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        // What is judged is the seller as issuing froze it, so the gaps must be there when the invoice is issued.
        $this->company = $this->reloaded();
        // Named as issuing asks, but short of what EN 16931 asks beyond it: the VAT number and the postal code.
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Atelier Durand SARL', identifiers: ['siren' => '732829320', 'siret' => '73282932000074'], addressLine1: '12 rue des Forges', city: 'Lyon'), self::heldNow());
        $this->em()->flush();
        $id = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);

        $this->client->request('GET', $this->path($id).'/factur-x.xml');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $refusal = $this->json();
        self::assertSame(['incomplete_document', ['count' => 2]], [$refusal['code'], $refusal['params']]);
        self::assertSame([
            ['code' => 'seller_vat_number_missing', 'params' => []],
            ['code' => 'seller_address_incomplete', 'params' => ['missing' => ['postalCode']]],
        ], $refusal['gaps']);
        $this->client->request('GET', $this->path($id).'/factur-x.pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], static::getContainer()->get(FakeFacturXPdf::class)->embedded, 'nothing refused reaches the PDF engine');
    }

    /** An invoice whose PDF could not be stored at issue has it stored by the worker's next pass, as a delivery note's is. */
    public function testAnInvoicesPdfNotStoredAtIssueIsStoredByTheWorkersNextPass(): void
    {
        $this->signedIn();
        $this->client->disableReboot();
        static::getContainer()->get(FakePdfRenderer::class)->failing = true;
        $id = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        static::getContainer()->get(FakePdfRenderer::class)->failing = false;
        $stored = fn (): mixed => $this->em()->getConnection()->fetchOne('SELECT pdf_file_id FROM invoice WHERE id = ?', [$id]);
        self::assertNull($stored());

        static::getContainer()->get(StoreMissingInvoicePdfsEveryQuarterHour::class)();

        $file = $stored();
        self::assertNotNull($file);
        static::getContainer()->get(StoreMissingInvoicePdfsEveryQuarterHour::class)();
        self::assertSame($file, $stored(), 'a second pass stores nothing again');
    }

    /** A pass's batch is spent on documents still missing their PDF only, as a delivery note's is. */
    public function testTheWorkersPassSpendsItsBatchOnInvoicesMissingTheirPdfAndGoesPastOneThatFails(): void
    {
        $this->signedIn();
        $this->client->disableReboot();
        $older = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $renderer->failing = true;
        $first = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        $second = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        // The invoice that kept its PDF made the oldest, so the batch reaches it first.
        $this->pastFiscalGuard('orders two issued invoices by day without waiting a day between them', "UPDATE invoice SET issue_date = issue_date - INTERVAL '1 day' WHERE id = ?", [$older]);
        $column = fn (string $name, string $invoice): mixed => $this->em()->getConnection()->fetchOne(\sprintf('SELECT %s FROM invoice WHERE id = ?', $name), [$invoice]);
        $print = static::getContainer()->get(PrintInvoice::class);

        $failed = $print->storeMissing($this->company->getId(), 2);
        self::assertSame(0, $failed->stored);
        self::assertSame([$column('number', $first), $column('number', $second)], array_keys($failed->failed), 'each invoice is tried, and each one failing is named by its number');

        $renderer->failing = false;
        $done = $print->storeMissing($this->company->getId(), 1);

        self::assertSame([1, []], [$done->stored, $done->failed]);
        self::assertNotNull($column('pdf_file_id', $first), 'the invoice keeping its PDF does not spend the batch');
        self::assertNull($column('pdf_file_id', $second), 'the batch is spent');
    }

    /** What one invoice's storing left unsaved goes with it, as a delivery note's does. */
    public function testAnInvoiceWhosePdfCannotBeRecordedLeavesTheNextOneItsOwn(): void
    {
        $this->signedIn();
        $this->client->disableReboot();
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $renderer->failing = true;
        $ids = [$this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]), $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]])];
        $renderer->failing = false;
        $print = static::getContainer()->get(PrintInvoice::class);

        $pass = RefusedFlush::ofTheFirstFile()->during($this->em(), fn (): MissingPdfsStored => $print->storeMissing($this->company->getId(), 5));

        self::assertSame([1, [RefusedFlush::SAID]], [$pass->stored, array_values($pass->failed)]);
        $stored = fn (): mixed => $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice WHERE pdf_file_id IS NOT NULL AND id IN (?, ?)', $ids);
        self::assertSame(1, $stored());
        self::assertSame([1, []], [($again = $print->storeMissing($this->company->getId(), 5))->stored, $again->failed], 'the one refused waits for the next pass alone');
        self::assertSame(2, $stored());
    }

    public function testAnInvoiceIssuedBeforeTheCompanyMovedAnswersTheSellerItWasIssuedBy(): void
    {
        $this->signedIn();
        // Kept across requests, so the renderer stays down while the invoice is issued: its first download renders it.
        $this->client->disableReboot();
        static::getContainer()->get(FakePdfRenderer::class)->failing = true;
        $id = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        static::getContainer()->get(FakePdfRenderer::class)->failing = false;
        $this->company = $this->reloaded();
        $this->company->reviseProfile(new CompanyProfile(
            legalName: 'Durand Industries SAS',
            identifiers: ['siren' => '732829320', 'vat_number' => 'FR44732829320'],
            addressLine1: '1 quai Nouveau',
            postalCode: '13002',
            city: 'Marseille',
            iban: 'FR7612345000019876543210987',
        ), self::heldNow());
        $this->em()->flush();

        $this->client->request('GET', $this->path($id).'/factur-x.xml');

        self::assertResponseIsSuccessful();
        $read = self::xpath((string) $this->client->getResponse()->getContent());
        self::assertSame(['Atelier Durand SARL', '12 rue des Forges', '69007', 'Lyon', 'FR7630006000011234567890189', 'AGRIFRPP'], [
            $read->evaluate('string(//ram:SellerTradeParty/ram:Name)'),
            $read->evaluate('string(//ram:SellerTradeParty/ram:PostalTradeAddress/ram:LineOne)'),
            $read->evaluate('string(//ram:SellerTradeParty/ram:PostalTradeAddress/ram:PostcodeCode)'),
            $read->evaluate('string(//ram:SellerTradeParty/ram:PostalTradeAddress/ram:CityName)'),
            $read->evaluate('string(//ram:PayeePartyCreditorFinancialAccount/ram:IBANID)'),
            $read->evaluate('string(//ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID)'),
        ]);

        $this->client->request('GET', $this->path($id).'/pdf');

        self::assertResponseIsSuccessful();
        $pdf = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<div class="company-name"><bdi>Atelier Durand SARL</bdi></div>', $pdf);
        self::assertStringContainsString('12 rue des Forges', $pdf);
        self::assertStringNotContainsString('Durand Industries', $pdf);
        self::assertStringNotContainsString('quai Nouveau', $pdf);
    }

    public function testThePdfCarriesTheXmlInTheInvoicesOwnPdf(): void
    {
        $this->signedIn();
        $id = $this->issued(['lines' => [$this->line('Réglage du tour', '2', 'C62', '150', 'TVA20')]]);
        $number = $this->stringAt($this->json(), 'number');
        $this->client->request('GET', $this->path($id).'/pdf');
        $stored = (string) $this->client->getResponse()->getContent();
        $this->client->request('GET', $this->path($id).'/factur-x.xml');
        $xml = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', $this->path($id).'/factur-x.pdf');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('content-type'));
        self::assertSame('inline; filename='.$number.'-factur-x.pdf', $response->headers->get('content-disposition'));
        $embedded = static::getContainer()->get(FakeFacturXPdf::class)->embedded;
        self::assertCount(1, $embedded);
        self::assertSame([$stored, $xml], $embedded[0], 'the PDF the invoice was issued with, and the same XML the XML route answers');
        self::assertStringStartsWith('%PDF-', (string) $response->getContent());

        // Kept for the next request: a reboot would hand it a fresh fake that does not fail.
        $this->client->disableReboot();
        static::getContainer()->get(FakeFacturXPdf::class)->failing = true;
        // Asked as the screen's HttpClient asks, which reads the refusal from the answer.
        $this->getJson($this->path($id).'/factur-x.pdf');
        $this->assertUnavailable(Unavailable::RENDERER);
    }

    /**
     * The one case reaching the Gotenberg compose.yaml pins (`make gate-api`, `make test-api` and CI's api job start it):
     * the page an issued invoice is printed from goes through the real Chromium, then the real remediation to Factur-X
     * with the XML the route answers, and Gotenberg's own validator (PDF/A-3b and the Factur-X rules, the XML's
     * Schematron included) must find the result compliant, with no fatal violation. A Gotenberg not started fails it.
     */
    public function testTheFacturXPdfMadeFromTheIssuedPageIsCompliantToGotenbergsOwnValidator(): void
    {
        $this->signedIn();
        $id = $this->issued(['lines' => [$this->line('Réglage du tour', '2', 'C62', '150', 'TVA20')]]);
        $pages = static::getContainer()->get(FakePdfRenderer::class)->rendered;
        $page = end($pages);
        self::assertIsString($page, 'issuing printed the invoice');
        $this->client->request('GET', $this->path($id).'/factur-x.xml');
        self::assertResponseIsSuccessful();
        $xml = (string) $this->client->getResponse()->getContent();
        $url = rtrim((string) static::getContainer()->getParameter('app.pdf.gotenberg_url'), '/');
        $http = HttpClient::create();

        $facturX = new GotenbergFacturXPdf($http, $url)->embed(new GotenbergPdfRenderer($http, $url)->render($page), $xml);

        $form = new FormDataPart([['files' => new DataPart($facturX, 'factur-x.pdf', 'application/pdf', '8bit')], 'profile' => 'Factur-X']);
        $answer = $http->request('POST', $url.'/forms/pdf/validate', ['headers' => $form->getPreparedHeaders()->toArray(), 'body' => $form->bodyToString(), 'timeout' => 60])->toArray();
        $report = $answer['factur-x.pdf'] ?? null;
        self::assertIsArray($report, json_encode($answer, \JSON_THROW_ON_ERROR));
        $violations = $report['violations'] ?? null;
        self::assertIsArray($violations);
        $fatal = array_values(array_filter($violations, static fn (mixed $violation): bool => !\is_array($violation) || 'warning' !== ($violation['severity'] ?? null)));
        self::assertSame(['Factur-X', true, []], [$report['profile'] ?? null, $report['compliant'] ?? null, $fatal], json_encode($report, \JSON_THROW_ON_ERROR));
    }

    public function testAFacturXPdfMadeWithViolationsLeftIsRefusedByNameNotHandedOutOrSaidUnreachable(): void
    {
        $this->signedIn();
        $id = $this->issued(['lines' => [$this->line('Réglage du tour', '2', 'C62', '150', 'TVA20')]]);
        $this->client->disableReboot();
        static::getContainer()->get(FakeFacturXPdf::class)->leftViolations = 2;

        $this->client->request('GET', $this->path($id).'/factur-x.pdf');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $refusal = $this->json();
        self::assertSame(['pdf_not_conformant', ['violations' => 2], []], [$refusal['code'], $refusal['params'], $refusal['gaps']]);
        self::assertStringNotContainsString('%PDF-', (string) $this->client->getResponse()->getContent());
    }

    public function testAnotherCompanysDocumentAndAMemberWithoutInvoiceReadFindNothing(): void
    {
        $this->signedIn();
        $id = $this->issued(['lines' => [$this->line('Réglage', '1', 'C62', '10', 'TVA20')]]);
        $globex = $this->frenchCompany('Globex');
        $this->createUser('globex@twes.local', 'password-1234', $globex, ['invoice.read'], 'member');
        $this->createUser('stock@twes.local', 'password-1234', $this->reloaded(), ['product.read'], 'stock');

        foreach (['globex@twes.local' => '/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$id, 'stock@twes.local' => $this->path($id)] as $email => $path) {
            $this->sendJson('POST', '/api/auth/logout');
            $this->login($email, 'password-1234');
            foreach (['/factur-x.xml', '/factur-x.pdf'] as $file) {
                $this->client->request('GET', $path.$file);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $email.$file);
            }
        }
    }

    public static function assertValidIfTheSchemaIsGiven(string $xml): void
    {
        $directory = getenv('FACTURX_XSD_DIR');
        if (!\is_string($directory) || '' === $directory) {
            return;
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document = new \DOMDocument();
        $document->loadXML($xml);
        $valid = $document->schemaValidate(rtrim($directory, '/').'/Factur-X_EN16931.xsd');
        $errors = \array_map(static fn (\LibXMLError $error): string => trim($error->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::assertSame([true, []], [$valid, $errors]);
    }

    private static function xpath(string $xml): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));
        $xpath = new \DOMXPath($document);
        foreach (['rsm' => 'CrossIndustryInvoice', 'ram' => 'ReusableAggregateBusinessInformationEntity', 'udt' => 'UnqualifiedDataType', 'qdt' => 'QualifiedDataType'] as $prefix => $name) {
            $xpath->registerNamespace($prefix, "urn:un:unece:uncefact:data:standard:$name:100");
        }

        return $xpath;
    }

    public function testAnIntraCommunityCustomerHoldsItsOwnCountrysVatNumberAndItsInvoiceNamesIt(): void
    {
        $this->createUser('desk@twes.local', 'password-1234', $this->company, ['customer.read', 'customer.write', 'invoice.read', 'invoice.write', 'invoice.issue'], 'member');
        $this->login('desk@twes.local', 'password-1234');
        $customers = '/api/companies/'.$this->company->getId()->toRfc4122().'/customers';

        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/customer-options');
        self::assertResponseIsSuccessful();
        $vat = array_values(array_filter($this->arrayAt($this->json(), 'identifiers'), static fn (mixed $identifier): bool => \is_array($identifier) && 'vat_number' === $identifier['key']))[0];
        self::assertIsString($vat['pattern']);
        self::assertSame(1, preg_match('#'.$vat['pattern'].'#', 'DE123456789'), 'the form accepts what the API accepts');

        $german = [
            'number' => 'CLI-0002', 'kind' => 'company', 'name' => 'Holzwerk Berlin', 'taxRegime' => 'intra_eu',
            'billingAddressLine1' => 'Torstraße 1', 'billingPostalCode' => '10119', 'billingCity' => 'Berlin', 'billingCountryCode' => 'DE',
            'defaultTaxComponentIds' => [], 'isActive' => true,
        ];
        $this->postJson($customers, [...$german, 'identifiers' => ['vat_number' => 'DE12345678']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('identifiers.vat_number', (string) $this->client->getResponse()->getContent());
        $this->postJson($customers, [...$german, 'identifiers' => ['vat_number' => 'DE123456789']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->customerId = $this->stringAt($this->json(), 'id');

        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $id = $this->issued(['lines' => [['description' => 'Arbre usiné', 'quantity' => '4', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '80', 'discountRate' => null, 'taxComponentIds' => []]]]);
        $this->client->request('GET', $this->path($id).'/factur-x.xml');

        self::assertResponseIsSuccessful();
        $read = self::xpath((string) $this->client->getResponse()->getContent());
        self::assertSame(['DE123456789', 'K'], [
            $read->evaluate('string(//ram:BuyerTradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"])'),
            $read->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode)'),
        ]);
    }

    /** @return list<string> */
    private static function strings(\DOMXPath $xpath, string $query): array
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        $values = [];
        foreach ($nodes as $node) {
            $values[] = $node->nodeValue ?? '';
        }

        return $values;
    }

    /** @param array<string, mixed> $invoice */
    private function issued(array $invoice): string
    {
        $this->postJson($this->path(), $this->invoice($invoice));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function invoice(array $changes): array
    {
        return [...['customerId' => $this->customerId, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => 30, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'operationCategory' => 'services', 'documentTaxComponentIds' => [], 'lines' => []], ...$changes];
    }

    /** @return array<string, mixed> */
    private function line(string $description, string $quantity, string $unit, string $price, string $tax, ?string $discountRate = null): array
    {
        $unitEntity = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($unit, $this->company->getId());
        $taxEntity = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($tax, $this->company->getId());
        self::assertNotNull($unitEntity);
        self::assertNotNull($taxEntity);

        return ['description' => $description, 'quantity' => $quantity, 'unitId' => $unitEntity->getId()->toRfc4122(), 'unitPriceNet' => $price, 'discountRate' => $discountRate, 'taxComponentIds' => [$taxEntity->getId()->toRfc4122()]];
    }

    private function frenchCompany(string $name): Company
    {
        $company = new Company($name, 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();

        return $company;
    }

    /** @param array<string, string> $identifiers */
    private function customer(Company $company, string $regime, array $identifiers): Customer
    {
        $taxRegime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('FR', $regime);
        self::assertNotNull($taxRegime);
        $profile = new CustomerProfile(CustomerKind::Company, 'Garage Martin', 'Garage Martin SAS', $identifiers, billingAddress: new PostalAddress('3 avenue Foch', null, '75016', 'Paris', 'FR'));
        $customer = Customer::create($company, 'CLI-0001', $profile, null, $taxRegime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    /** The company as the database holds it now: the test client's requests reboot the kernel and its entity manager. */
    private function reloaded(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);

        return $company;
    }

    private function signedIn(): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, ['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'quote.read', 'quote.write'], 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function path(?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/invoices'.(null === $id ? '' : '/'.$id);
    }
}
