<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Files\Application\FileStorage;
use App\Files\Infrastructure\Doctrine\UnnamedFiles;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Contact;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\ContactDetails;
use App\Module\Invoices\Application\Bulk\BulkAction;
use App\Module\Invoices\Application\Bulk\CheckInvoicesInBulk;
use App\Module\Invoices\Application\InvoiceInput;
use App\Module\Invoices\Application\InvoiceLineInput;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Application\Print\PrintInvoice;
use App\Module\Invoices\Application\Receiver\InvoiceReceiverSettings;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\Repository\PaymentInstrumentRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\ListLimits;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\DocumentWatermark;
use App\Shared\Domain\ValueObject\WatermarkIntensity;
use App\Shared\Domain\ValueObject\WatermarkSpread;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\FakePdfRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class InvoicesTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private const string ABSENT = '0192c3a4-0000-7000-8000-000000000000';
    /** What a row with no number yet stands as in a list assertion. */
    private const string DRAFT = '(draft)';

    private Company $company;
    private string $customerId;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customerId = $this->customer('CLI-0001', 'standard', [$this->tax('RS1')->getId()], '5')->getId()->toRfc4122();
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250', '900.5'), $this->unit('C62'), null, [$this->tax('FODEC')->getId(), $this->tax('TVA19')->getId()], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testTheOptionsSayWhatTheInvoiceFormAsksFor(): void
    {
        $this->signedIn(['invoice.read']);

        $this->getJson($this->companyPath().'/invoice-options');

        self::assertResponseIsSuccessful();
        $options = $this->json();
        self::assertSame(['TND', 3], [$options['currency'], $options['currencyScale']]);
        self::assertSame(['000'], array_column($this->arrayAt($options, 'establishments'), 'code'));
        // Neither the book of customers nor the catalogue is here: both are asked for a few at a time (InvoicePickTest).
        self::assertArrayNotHasKey('customers', $options);
        self::assertArrayNotHasKey('products', $options);
        $taxes = array_column($this->arrayAt($options, 'taxes'), null, 'code');
        self::assertIsArray($taxes['TVA19']);
        self::assertIsArray($taxes['TIMBRE']);
        self::assertIsArray($taxes['RS1']);
        self::assertSame(['percentage_line', 'vat', '19.000', null, null, true], [$taxes['TVA19']['kind'], $taxes['TVA19']['family'], $taxes['TVA19']['rate'], $taxes['TVA19']['amount'], $taxes['TVA19']['threshold'], $taxes['TVA19']['isDefault']]);
        self::assertSame(['fixed_document', 'stamp', null, '1.000', null, true], [$taxes['TIMBRE']['kind'], $taxes['TIMBRE']['family'], $taxes['TIMBRE']['rate'], $taxes['TIMBRE']['amount'], $taxes['TIMBRE']['threshold'], $taxes['TIMBRE']['isDefault']]);
        self::assertSame(['withholding_total', '1.000', '1000.000', false], [$taxes['RS1']['kind'], $taxes['RS1']['rate'], $taxes['RS1']['threshold'], $taxes['RS1']['isDefault']]);
    }

    public function testAWriterDraftsAnInvoiceWhoseFiguresApplyItsDiscountsItsStampAndItsWithholding(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);

        $this->postJson($this->path(), $this->invoice([
            'supplyDate' => '2026-09-10',
            'paymentTermsDays' => 45,
            'customerReference' => 'PO-77',
            'notesPrinted' => 'Merci',
            'lines' => [
                ['description' => 'Conseil', 'quantity' => '2', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '500', 'discountRate' => '10', 'taxComponentIds' => [$this->taxId('TVA19')]],
                ['productId' => $this->productId, 'quantity' => '1'],
            ],
            'discountAmount' => '1125',
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->json();
        self::assertSame(['invoice', 'draft', null, null, null], [$invoice['type'], $invoice['status'], $invoice['number'], $invoice['issueDate'], $invoice['correctsInvoiceId']]);
        self::assertSame([$this->establishmentId(), $this->customerId], [$invoice['establishmentId'], $invoice['customerId']]);
        self::assertSame(['2026-09-10', 45, 'PO-77', 'Merci', null, '1125.000'], [$invoice['supplyDate'], $invoice['paymentTermsDays'], $invoice['customerReference'], $invoice['notesPrinted'], $invoice['notesInternal'], $invoice['discountAmount']]);
        self::assertSame([$this->taxId('TIMBRE'), $this->taxId('RS1')], $invoice['documentTaxComponentIds'], 'left out, the company\'s stamp and the customer\'s withholding');
        // A document carries the words for what it names, so a form that opens it need not be handed the company's
        // whole book of customers or its catalogue to say who and what (docs/SPEC.md § 7, 2026-09-17, ruling 3).
        self::assertSame('Carthage Conseil', $invoice['customerName']);
        $lines = $this->arrayAt($invoice, 'lines');
        self::assertSame([null, 'ART-001'], array_column($lines, 'productReference'));
        self::assertSame([null, 'Portable 14"'], array_column($lines, 'productName'));
        self::assertSame(['10.000', null], array_column($lines, 'discountRate'));
        self::assertSame(['Conseil', 'Portable 14"'], array_column($lines, 'description'));
        self::assertSame([[$this->taxId('TVA19')], [$this->taxId('FODEC'), $this->taxId('TVA19')]], array_column($lines, 'taxComponentIds'));
        self::assertSame(['900.000', '1250.000'], array_column($lines, 'net'));
        // 2150 of lines less 1125 is 1025. The discount is spread pro rata over the two tax groups, 900:1250, the
        // remainder to the largest: 470.930 and 654.070 off. FODEC is 1 % of 595.930, 5.959, and enters its VAT base:
        // VAT 19 % of 429.070 + 595.930 + 5.959 is 195.882. 1025 + 201.841 = 1226.841 reaches the RS1 threshold: 1 %
        // of it, 12.268, is withheld from what is due, and the stamp adds 1.000 to the total.
        self::assertSame(['2150.000', '1125.000', '1025.000'], [$invoice['subtotalNet'], $invoice['documentDiscount'], $invoice['totalNet']]);
        $taxes = $this->arrayAt($invoice, 'taxes');
        self::assertSame([['TVA19', '195.882'], ['FODEC', '5.959']], \array_map(null, array_column($taxes, 'code'), array_column($taxes, 'amount')), 'in the order they first appear');
        self::assertSame([['TIMBRE', '1.000']], \array_map(static fn (mixed $charge): array => \is_array($charge) ? [$charge['code'], $charge['amount']] : [], $this->arrayAt($invoice, 'fixedTaxes')));
        self::assertSame(['201.841', '1227.841'], [$invoice['totalTax'], $invoice['total']]);
        self::assertSame([['RS1', '1226.841', '12.268']], \array_map(static fn (mixed $held): array => \is_array($held) ? [$held['code'], $held['base'], $held['amount']] : [], $this->arrayAt($invoice, 'withholdings')));
        self::assertSame('1215.573', $invoice['amountDue']);
        // What the customer owes once the withholding is off, counted here so the screen never redoes it.
        self::assertSame('1215.573', $invoice['netToPay']);

        $this->getJson($this->path($this->stringAt($invoice, 'id')));
        self::assertResponseIsSuccessful();
        self::assertSame('1215.573', $this->json()['amountDue'], 'the stored draft totals the same');
        $this->getJson($this->path());
        self::assertCount(1, $this->jsonList());
        self::assertSame('[]', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.created'"));
    }

    // docs/SPEC.md § 7, row 60: the list as a file, under the search, filters and order the screen shows.
    public function testTheInvoicesListIsDownloadedAsAFileUnderWhatTheScreenShows(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->stepUp('password-1234');
        $this->postJson($this->path(), $this->invoice(['customerReference' => 'PO-77', 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $issued = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($issued).'/issue', null);
        [$total, $due, $number] = [$this->stringAt($this->json(), 'total'), $this->stringAt($this->json(), 'amountDue'), $this->stringAt($this->json(), 'number')];
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));

        $this->exportFile($this->companyPath().'/exports/invoices.csv');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('invoices.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $lines = $this->exported();
        $header = \array_map(\strval(...), str_getcsv(ltrim($lines[0], "\xEF\xBB\xBF"), escape: ''));
        self::assertCount(3, $lines, 'the header, the issued invoice and the draft');
        $byNumber = [];
        foreach (\array_slice($lines, 1) as $line) {
            $row = array_combine($header, \array_map(\strval(...), str_getcsv($line, escape: '')));
            $byNumber[$row['number']] = $row;
        }
        $first = $byNumber[$number];
        self::assertSame(['invoice', 'issued', 'CLI-0001', 'Carthage Conseil', 'TND', $total, $due, 'PO-77'], [$first['type'], $first['status'], $first['customer_number'], $first['customer'], $first['currency'], $first['total'], $first['amount_due'], $first['customer_reference']]);
        self::assertNotSame($total, $due, 'the customer withholds, so what is due is not the total');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $first['issue_date']);
        self::assertSame(['draft', 'CLI-0001', ''], [$byNumber['']['status'], $byNumber['']['customer_number'], $byNumber['']['issue_date']], 'a draft has no number or day yet');

        self::assertCount(2, $this->exportedFrom('?status=draft'), 'the draft alone');
        // The combined filters of the list narrow the file the same way, and a filter it has not is refused.
        self::assertCount(3, $this->exportedFrom('?status[]=draft&status[]=issued'), 'both, OR\'d');
        self::assertCount(2, $this->exportedFrom('?status[]=draft&status[]=issued&documentType[]=invoice&customerId[]='.$this->customerId.'&totalGross[min]=0&issueDate[from]=2001-01-01'), 'the issued one alone: a draft has no day or total to be inside an interval');
        $this->exportFile($this->companyPath().'/exports/invoices.csv?status[]=paid-ish');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(2, $this->exportedFrom('?status=issued'));
        self::assertCount(1, $this->exportedFrom('?documentType=credit_note'), 'no credit note: the header alone');
        self::assertCount(2, $this->exportedFrom('?q='.$number));
        self::assertSame($number, explode(',', $this->exportedFrom('?order[number]=asc')[1])[0]);
    }

    public function testWhoCannotReadInvoicesIsAnsweredAsAStrangerWhenExporting(): void
    {
        $this->signedIn(['customer.read']);

        $this->exportFile($this->companyPath().'/exports/invoices.csv');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testWhatTheShapeOrTheCompanyRefusesAnswersUnprocessableNamingTheField(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $piece = ['description' => 'Pièce', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10'];
        $exempt = $this->customer('CLI-0002', 'exempt')->getId()->toRfc4122();
        $deactivated = $this->customer('CLI-0003', 'standard');
        $deactivated->revise('CLI-0003', $deactivated->getProfile(), null, $deactivated->getTaxRegime(), [], false, self::heldNow());
        $this->em()->flush();
        $gone = $deactivated->getId()->toRfc4122();

        foreach ([
            ['customerId', ['customerId' => self::ABSENT], 'unknown_choice', []],
            ['establishmentId', ['establishmentId' => self::ABSENT], 'unknown_choice', []],
            ['supplyDate', ['supplyDate' => '10/09/2026'], 'not_a_date', []],
            ['paymentTermsDays', ['paymentTermsDays' => 400], 'invalid_payment_terms', ['max' => 365]],
            ['discountAmount', ['discountAmount' => '-1'], 'invalid_discount', ['decimals' => 3]],
            ['discountAmount', ['lines' => [$piece], 'discountAmount' => '10.001'], 'discount_above_total', []],
            ['lines[0].discountRate', ['lines' => [[...$piece, 'discountRate' => '101']]], 'invalid_rate', []],
            ['lines[0].discountAmount', ['lines' => [[...$piece, 'discountRate' => '5', 'discountAmount' => '1']]], 'discount_rate_or_amount', []],
            ['lines[0][description]', ['lines' => [[...$piece, 'description' => str_repeat('x', 5001)]]], 'invalid_text', ['max' => 5000]],
            ['lines[0].quantity', ['lines' => [[...$piece, 'quantity' => '1.5']]], 'quantity_decimals', ['unit' => 'C62', 'decimals' => 0]],
            ['lines[0].quantity', ['lines' => [[...$piece, 'quantity' => '99999999999', 'unitPriceNet' => '9999']]], 'amount_too_large', []],
            ['lines[0].taxComponentIds', ['lines' => [[...$piece, 'taxComponentIds' => [$this->taxId('TIMBRE')]]]], 'tax_on_document', ['tax' => 'TIMBRE']],
            ['lines[0].taxComponentIds', ['lines' => [[...$piece, 'taxComponentIds' => [$this->taxId('TVA19'), $this->taxId('TVA19')]]]], 'tax_twice', ['tax' => 'TVA19']],
            ['lines[0].taxComponentIds', ['customerId' => $exempt, 'lines' => [[...$piece, 'taxComponentIds' => [$this->taxId('TVA19')]]]], 'regime_excludes_tax', ['tax' => 'TVA19']],
            ['documentTaxComponentIds', ['documentTaxComponentIds' => [$this->taxId('TVA19')]], 'tax_on_line', ['tax' => 'TVA19']],
            ['documentTaxComponentIds', ['documentTaxComponentIds' => [self::ABSENT]], 'unknown_tax', []],
            // An empty string is no id: refused by name, where it used to end in a server error.
            ['establishmentId', ['establishmentId' => ''], 'unknown_choice', []],
            ['lines[0][productId]', ['lines' => [[...$piece, 'productId' => '']]], 'unknown_choice', []],
            ['lines[0][taxComponentIds][0]', ['lines' => [[...$piece, 'taxComponentIds' => ['']]]], 'unknown_choice', []],
            ['documentTaxComponentIds[0]', ['documentTaxComponentIds' => ['']], 'unknown_choice', []],
        ] as [$field, $change, $reason, $params]) {
            $this->postJson($this->path(), $this->invoice($change));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field, (string) $this->client->getResponse()->getContent());
            self::assertSame([$reason, $params], $this->refusalOf($field), $field.': the refusal names its field and why, which the screen says');
        }
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => ['first' => $this->taxId('TIMBRE')]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a JSON object is not a list');

        // A customer deactivated since is refused naming `customerId` before the colon: the screens tell it from any other
        // refusal by that word, never by the English that follows.
        $this->postJson($this->path(), $this->invoice(['customerId' => $gone]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith('customerId: ', $this->stringAt($this->json(), 'detail'));
        self::assertSame(['customer_deactivated', ['number' => 'CLI-0003']], $this->refusalOf('customerId'), 'the screen says which customer and why');
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => 1, 'customerReference' => 'PO-78', 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => 1, 'customerReference' => 'PO-79', 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path($id));
        self::assertSame(['PO-78', 2], [$this->json()['customerReference'], $this->json()['version']]);
    }

    /** A document's lines are one field of it: a revision of them alone moves the version its form is checked against. */
    public function testARevisionOfItsLinesAloneMovesTheVersion(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $sold = ['productId' => $this->productId, 'quantity' => '1'];
        $gesture = ['description' => 'Geste commercial', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => []];
        $this->postJson($this->path(), $this->invoice(['lines' => [$sold, $gesture]]));
        $id = $this->stringAt($this->json(), 'id');
        $gross = $this->json()['totalGross'];

        // The same lines in another order: every total stays, and only the lines say the invoice changed.
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => 1, 'lines' => [$gesture, $sold]]));

        self::assertResponseIsSuccessful();
        self::assertSame($gross, $this->json()['totalGross']);
        self::assertSame(2, $this->json()['version']);
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => 1, 'customerReference' => 'PO-78', 'lines' => [$gesture, $sold]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testAnIssuedPdfStoredAfterTheInvoiceWasSavedSinceItWasReadIsKept(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        // Kept across requests, so the renderer is down while the invoice is issued and nothing is stored then.
        $this->client->disableReboot();
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $renderer->failing = true;
        $id = $this->issuedInvoice();
        $renderer->failing = false;
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT pdf_file_id FROM invoice WHERE id = ?', [$id]));
        $version = $this->storedVersion('invoice', $id);
        // Read as a download reads it, then a payment saves the invoice before its PDF is stored.
        self::assertNotNull($this->em()->find(Invoice::class, Uuid::fromString($id)));
        $this->em()->getConnection()->executeStatement('UPDATE invoice SET version = version + 1 WHERE id = ?', [$id]);

        static::getContainer()->get(PrintInvoice::class)->storeIssued($this->company->getId(), Uuid::fromString($id));

        self::assertNotNull($this->em()->getConnection()->fetchOne('SELECT pdf_file_id FROM invoice WHERE id = ?', [$id]));
        self::assertSame($version + 2, $this->storedVersion('invoice', $id));
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => 1, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->invoice(['customerReference' => 'PO-78', 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    public function testARevisionIsAuditedAndADraftIsCancelledOnceAndThenFixed(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $this->storedVersion('invoice', $id), 'customerReference' => 'PO-78', 'documentTaxComponentIds' => [], 'lines' => [['productId' => $this->productId, 'quantity' => '3', 'discountRate' => '5']]]));

        self::assertResponseIsSuccessful();
        $invoice = $this->json();
        self::assertSame(['PO-78', [], ['5.000']], [$invoice['customerReference'], $invoice['documentTaxComponentIds'], array_column($this->arrayAt($invoice, 'lines'), 'discountRate')]);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.revised'");
        self::assertIsString($changes);
        self::assertSame(['fields' => ['customerReference', 'documentTaxComponentIds', 'lines']], json_decode($changes, true));

        $this->postJson($this->path($id).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('cancelled', $this->json()['status']);
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $this->storedVersion('invoice', $id)]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a cancelled invoice is no longer revised');
        self::assertSame(['invoice_draft_cancelled', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($id).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoice is cancelled once');
        self::assertSame(['invoice_cancelled_already', []], $this->refusedWholeAs(), 'the reason it is said with');

        $this->sendJson('PUT', $this->path(self::ABSENT), $this->invoice(['version' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path(self::ABSENT).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnIssuerNumbersAnInvoiceWithoutGapsAndItThenAnswersWhatIssuingWrote(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $today = self::dayOf($this->company);
        $number = static fn (int $sequence): string => \sprintf('FAC-%s-%s-%05d', substr($today, 0, 4), substr($today, 5, 2), $sequence);
        $inDays = static fn (int $days): string => new \DateTimeImmutable($today)->modify("+$days days")->format('Y-m-d');
        $this->postJson($this->path(), $this->invoice(['paymentTermsDays' => 45, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $draft = $this->json();

        $this->postJson($this->path($id).'/issue', null);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $invoice = $this->json();
        self::assertSame(['issued', $number(1), $today, $inDays(45), 45, 'fr'], [$invoice['status'], $invoice['number'], $invoice['issueDate'], $invoice['dueDate'], $invoice['paymentTermsDays'], $invoice['language']]);
        self::assertSame([$draft['total'], $draft['amountDue'], '0.000', '0.000'], [$invoice['total'], $invoice['amountDue'], $invoice['amountPaid'], $invoice['amountCredited']]);
        self::assertSame([[], null], [$invoice['mentions'], $invoice['footer']], 'a Tunisian standard customer of a standard company prints no mention');
        $snapshot = $this->arrayAt($invoice, 'customerSnapshot');
        self::assertSame(['CLI-0001', 'Carthage Conseil', 'standard'], [$snapshot['number'], $snapshot['name'], $snapshot['taxRegimeCode']]);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.issued'");
        self::assertIsString($changes);
        self::assertSame(['number' => $number(1)], json_decode($changes, true));

        $this->pastFiscalGuard('an issued invoice\'s stored line changed behind its back, which the API must never recompute', 'UPDATE invoice_line SET unit_price_net = 1 WHERE invoice_id = ?', [$id]);
        $this->getJson($this->path($id));
        self::assertSame([$draft['total'], $draft['amountDue'], $draft['taxes']], [$this->json()['total'], $this->json()['amountDue'], $this->json()['taxes']], 'an issued invoice is never recomputed');
        self::assertSame(array_column($this->arrayAt($draft, 'lines'), 'net'), array_column($this->arrayAt($this->json(), 'lines'), 'net'));

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $this->storedVersion('invoice', $id)]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an issued invoice is no longer revised');
        self::assertSame(['invoice_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        // Sent again as the screen held it before its answer was lost: the state it stands in is said, never a save since.
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $this->storedVersion('invoice', $id) - 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a resend with the version the screen held');
        self::assertSame(['invoice_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'said as its state, not as a save since');
        $this->postJson($this->path($id).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an issued invoice is corrected by a credit note, never cancelled');
        self::assertSame(['invoice_not_cancellable', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoice is numbered once');
        self::assertSame(['invoice_issued_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');

        $this->postJson($this->path(), $this->invoice());
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an invoice without a line is not issued');
        self::assertStringContainsString('lines', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([$number(2), 30, $inDays(30)], [$this->json()['number'], $this->json()['paymentTermsDays'], $this->json()['dueDate']], 'terms left out are the customer\'s at issue, and a refused issue gave its number back');

        $this->postJson($this->path(self::ABSENT).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAWriterDraftsButDoesNotIssue(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path($id).'/issue', null);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'issuing needs invoice.issue');
        $this->getJson($this->path($id));
        self::assertSame(['draft', null, null, null], [$this->json()['status'], $this->json()['number'], $this->json()['dueDate'], $this->json()['customerSnapshot']]);
    }

    public function testAnIssuedLineKeepsItsProductsCostForWhoMayReadCosts(): void
    {
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read'], 'reader');
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'product.cost.read']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame([null], $this->costs($this->json()), 'a draft freezes nothing');

        $this->postJson($this->path($id).'/issue', null);
        self::assertSame(['900.5000'], $this->costs($this->json()), 'issuing copies the product\'s cost (docs/SPEC.md § 7, 2026-09-24 11:40)');
        $this->getJson($this->path($id));
        self::assertSame(['900.5000'], $this->costs($this->json()));
        $this->getJson($this->path());
        self::assertSame(['900.5000'], $this->costs($this->jsonList()[0]));

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($id));
        self::assertSame([null], $this->costs($this->json()), 'a cost is read only with product.cost.read');
        $this->getJson($this->path());
        self::assertSame([null], $this->costs($this->jsonList()[0]));
    }

    /**
     * A credit note's lines take back the product's cost at the note's own issue, as they always have, or, where the
     * company chose `credit_note.cost` « as credited », the cost the invoice's line froze, so crediting a whole sale
     * gives back its margin exactly. Margin is all it moves: stock comes back at the sale movement's cost either way.
     */
    public function testACreditNoteTakesBackTheCostOfItsIssueOrTheCostItsInvoiceFroze(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'product.cost.read', 'company.read', 'company.settings']);
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/settings?chain=parties');
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => 'credit_note.cost' === $row['key']))[0] ?? null;
        self::assertNotNull($row, 'the choice is offered with the parties');
        self::assertSame(['at_issue', 'at_issue', ['at_issue', 'as_credited']], [$row['value'], $row['default'], $row['choices']]);

        $sold = [];
        foreach ([1, 2] as $each) {
            $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
            $sold[$each] = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($sold[$each]).'/issue', null);
            self::assertSame(['900.5000'], $this->costs($this->json()));
        }
        $this->em()->getConnection()->executeStatement('UPDATE product SET cost_price = ? WHERE id = ?', ['1000.0000', $this->productId]);

        self::assertSame(['1000.0000'], $this->costs($this->issuedCreditNoteOf($sold[1])), 'by default, the cost at the credit note\'s issue');
        $this->companyChooses($this->company, 'credit_note.cost', 'as_credited');
        self::assertSame(['900.5000'], $this->costs($this->issuedCreditNoteOf($sold[2])), 'as credited, the cost its invoice froze');
    }

    /** Each credit note reads its invoice's lines and products: once for the page, not once a row. */
    public function testAPageOfCreditNotesReadsTheirInvoicesOnce(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $path = $this->path().'?documentType[]=credit_note';
        $this->issuedCreditNoteOf($this->issuedInvoice());
        $this->issuedCreditNoteOf($this->issuedInvoice());
        $two = $this->statementsForAPageOf($path, 2);
        $this->issuedCreditNoteOf($this->issuedInvoice());
        $this->issuedCreditNoteOf($this->issuedInvoice());

        self::assertSame($two, $this->statementsForAPageOf($path, 4));
    }

    /** @return array<string, mixed> the credit note of the whole invoice, issued */
    private function issuedCreditNoteOf(string $invoice): array
    {
        $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    public function testALineNamesALotOnlyForAProductTrackedByOne(): void
    {
        // docs/SPEC.md § 7, 2026-09-24 12:40 row 5.
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1', 'lotCode' => 'L-1']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an untracked product names no lot');
        self::assertStringContainsString('lines[0].lotCode', (string) $this->client->getResponse()->getContent());

        $product = $this->em()->find(Product::class, $this->productId);
        self::assertNotNull($product);
        $product->track(ProductTracking::Lot, self::heldNow());
        $this->em()->flush();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1', 'lotCode' => ' L-1 ']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([['L-1', 'lot']], \array_map(static fn (array $line): array => [$line['lotCode'] ?? null, $line['productTracking'] ?? null], $this->lines($this->json())));
    }

    // docs/SPEC.md § 7, 2026-09-26 22:24: a company's documents carry its logo; an issued one keeps the logo it was issued with.
    public function testTheCompanysLogoIsPrintedOnItsInvoicesAndAnIssuedOneKeepsItsOwn(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertStringNotContainsString('class="logo"', (string) $this->client->getResponse()->getContent(), 'no logo, no picture');

        static::getContainer()->get(CompanyLogo::class)->set($this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company'), 'logo.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true), null);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertStringContainsString('<img class="logo" src="data:image/png;base64,', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        static::getContainer()->get(CompanyLogo::class)->remove($this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company'), null);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertStringContainsString('<img class="logo" src="data:image/png;base64,', (string) $this->client->getResponse()->getContent(), 'an issued invoice is served as it was issued, logo included');
    }

    // docs/SPEC.md § 7, 2026-11-06 21:17: a copy printed again keeps the logo it was issued with, unless the company reprints in today's look.
    public function testACopyOfAnIssuedInvoiceKeepsTheLogoItWasIssuedWith(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $kept = $this->companyLogo($this->company->getId(), self::RED_LOGO);
        self::assertNotNull($kept);
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->companyLogo($this->company->getId(), self::BLUE_LOGO);
        $copy = function (string $kind) use ($id): string {
            $this->client->request('GET', $this->path($id).'/pdf/'.$kind);
            self::assertResponseIsSuccessful();

            return (string) $this->client->getResponse()->getContent();
        };
        self::assertStringContainsString(self::RED_LOGO, $copy('duplicate'), 'a duplicate prints the logo it was issued with');
        self::assertStringNotContainsString(self::BLUE_LOGO, $copy('duplicate'));
        self::assertStringContainsString(self::RED_LOGO, $copy('current'));
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertStringContainsString(self::RED_LOGO, (string) $this->client->getResponse()->getContent(), 'the original is as issued');
        self::assertSame([], static::getContainer()->get(UnnamedFiles::class)->among($this->company->getId(), [$kept->toRfc4122()]), 'the logo it kept is named while it names it, so no erasure or undo takes it');

        $this->give('document.look_as_issued', false);
        self::assertStringContainsString(self::BLUE_LOGO, $copy('duplicate'), 'in today\'s look it prints today\'s logo');
        $this->companyLogo($this->company->getId(), null);
        self::assertStringNotContainsString('class="logo"', $copy('duplicate'), 'and none once it is removed');

        $this->give('document.look_as_issued', true);
        self::assertStringContainsString(self::RED_LOGO, $copy('duplicate'), 'a removed logo still prints on what kept it');
    }

    /** The watermark's turn is part of the look a duplicate keeps, as its logo is: the company's change reaches it only in today's look. */
    public function testADuplicateKeepsTheTurnItsWatermarkWasIssuedWith(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->give('document.watermark_turn', '45');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->give('document.watermark_turn', '0');
        $duplicate = function () use ($id): string {
            $this->client->request('GET', $this->path($id).'/pdf/duplicate');
            self::assertResponseIsSuccessful();

            return (string) $this->client->getResponse()->getContent();
        };

        self::assertStringContainsString('transform: rotate(-45deg); font-size: 96pt;', $duplicate(), 'a duplicate turns its word as it was issued');
        $this->give('document.look_as_issued', false);
        self::assertStringContainsString('transform: rotate(-0deg); font-size: 96pt;', $duplicate(), 'in today\'s look it turns as the company says today');
    }

    public function testACopyOfAnIssuedInvoiceKeepsTheWordingOfItsLabels(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->printedLabel($this->company->getId(), 'invoice.title', 'Facture de vente');
        $this->printedLabel(null, 'invoice.customer', 'Acheteur');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->printedLabel($this->company->getId(), 'invoice.title', 'Note de débit');
        $this->printedLabel(null, 'invoice.customer', null);
        $this->printedLabel($this->company->getId(), 'invoice.issue_date', 'Émise le');
        $print = function (string $path) use ($id): string {
            $this->client->request('GET', $this->path($id).$path);
            self::assertResponseIsSuccessful();

            return (string) $this->client->getResponse()->getContent();
        };
        foreach (['/pdf/duplicate', '/pdf/current', '/pdf'] as $path) {
            $printed = $print($path);
            self::assertStringContainsString('Facture de vente', $printed, $path.' prints the title as worded when issued');
            self::assertStringContainsString('Acheteur', $printed, $path.' keeps the installation\'s wording taken back since');
            self::assertStringNotContainsString('Note de débit', $printed);
            self::assertStringNotContainsString('Émise le', $printed, $path.' takes no wording given since, the shipped one being kept');
        }

        $this->give('document.look_as_issued', false);
        $copy = $print('/pdf/duplicate');
        self::assertStringContainsString('Note de débit', $copy, 'in today\'s look a copy takes today\'s wording');
        self::assertStringContainsString('Émise le', $copy);
        self::assertStringNotContainsString('Acheteur', $copy);
        self::assertStringContainsString('Facture de vente', $print('/pdf'), 'the original keeps its look whatever the company chose');
    }

    public function testAnInvoiceIssuedWithNoLogoPrintsNoneOnItsCopiesOnceOneIsSet(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->companyLogo($this->company->getId(), self::RED_LOGO);
        $this->client->request('GET', $this->path($id).'/pdf/duplicate');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('class="logo"', (string) $this->client->getResponse()->getContent(), 'it had no logo when issued, so its copy has none');
    }

    public function testACopyOfAnIssuedInvoiceSaysSoAndNeverTouchesTheStoredOriginal(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->client->request('GET', $this->path($id).'/pdf/duplicate');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft has no original to copy');

        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $number = $this->stringAt($this->json(), 'number');
        $sha = $this->em()->getConnection()->fetchOne('SELECT f.sha256 FROM file f JOIN invoice i ON i.pdf_file_id = f.id WHERE i.id = ?', [$id]);

        $this->client->request('GET', $this->path($id).'/pdf/duplicate');
        self::assertResponseIsSuccessful();
        $duplicate = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('DUPLICATA', $duplicate);
        self::assertStringContainsString(str_replace('/', '-', $number).'-duplicate.pdf', (string) $this->client->getResponse()->headers->get('content-disposition'));
        self::assertNotSame($sha, hash('sha256', $duplicate));

        $this->client->request('GET', $this->path($id).'/pdf/current');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('COPIE', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertSame($sha, hash('sha256', (string) $this->client->getResponse()->getContent()), 'the original is still the stored file');
        self::assertSame($sha, $this->em()->getConnection()->fetchOne('SELECT f.sha256 FROM file f JOIN invoice i ON i.pdf_file_id = f.id WHERE i.id = ?', [$id]));

        $this->client->request('GET', $this->path($id).'/pdf/other');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'only the two kinds exist');
        $this->client->request('GET', $this->path(self::ABSENT).'/pdf/duplicate');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnUpToDateCopyStampsAPartPaymentWithWhatIsLeftAndTheDayOnlyWhenTheCompanyAsks(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayAsDate($this->company);
        $id = $this->issuedInvoice();
        $this->postJson($this->path($id).'/payments', ['date' => $today->format('Y-m-d'), 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->client->request('GET', $this->path($id).'/pdf/current');
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-testid="paid-stamp"', $page, 'off unless the company asks');
        self::assertStringContainsString("Arrêtée la présente facture à la somme TTC de\u{00A0}:", $page, 'the total in words, on by default, closes the invoice');

        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company')), 'document.paid_stamp', SettingLevel::Company, true, null);
        $this->client->request('GET', $this->path($id).'/pdf/current');
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('RÉGLÉE PARTIELLEMENT', $page);
        self::assertMatchesRegularExpression('/data-testid="paid-stamp-balance">Reste dû [0-9\s\x{00A0}\x{202F},.]+ au '.preg_quote($today->format('d/m/Y'), '/').'</u', $page);
    }

    /** What was to pay when it was issued stays on the page a payment follows; the copy up to date adds what is left. */
    public function testADuplicatePrintsTheNetToPayAsItWasIssuedWhateverWasPaidSince(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $id = $this->issuedInvoice();
        $row = function (string $copy, string $class) use ($id): ?string {
            $this->client->request('GET', $this->path($id).'/pdf/'.$copy);
            self::assertResponseIsSuccessful();

            return 1 === preg_match('/<tr class="'.$class.'"><td>[^<]*<\/td><td class="number">([^<]*)</u', (string) $this->client->getResponse()->getContent(), $found) ? $found[1] : null;
        };
        $issued = $row('duplicate', 'due');
        self::assertNotNull($issued);
        self::assertNull($row('current', 'left'), 'nothing was paid or credited yet');

        $this->postJson($this->path($id).'/payments', ['date' => self::dayOf($this->company), 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertSame($issued, $row('duplicate', 'due'));
        self::assertNull($row('duplicate', 'left'), 'a duplicate shows the document as issued');
        self::assertSame($issued, $row('current', 'due'));
        self::assertNotNull($row('current', 'left'));
        self::assertNotSame($issued, $row('current', 'left'));
    }

    /** The original can be stored after a payment, when the renderer was down or the worker late: it prints as issued. */
    public function testAnOriginalStoredAfterAPaymentStillPrintsTheNetToPayItWasIssuedWith(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'payment.write']);
        $row = '/<tr class="due">.*?<\\/tr>/su';
        $this->client->request('GET', $this->path($this->issuedInvoice()).'/pdf');
        self::assertSame(1, preg_match($row, (string) $this->client->getResponse()->getContent(), $asIssued));

        // Kept across the requests, so the renderer is still down when the invoice is issued.
        $this->client->disableReboot();
        static::getContainer()->get(FakePdfRenderer::class)->failing = true;
        $late = $this->issuedInvoice();
        static::getContainer()->get(FakePdfRenderer::class)->failing = false;
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT pdf_file_id FROM invoice WHERE id = ?', [$late]));
        $this->postJson($this->path($late).'/payments', ['date' => self::dayOf($this->company), 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->client->request('GET', $this->path($late).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match($row, (string) $this->client->getResponse()->getContent(), $storedLate));
        self::assertSame($asIssued, $storedLate);
    }

    public function testACopyIsDatedByTheCompanysDayWhileTheServersIsStillTheDayBefore(): void
    {
        // At 23:30 UTC it is already the next day in Tunis: the template turned the company's day back into the server's.
        self::mockTime(new \DateTimeImmutable('2026-10-06 23:30:00', new \DateTimeZone('UTC')));
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $id = $this->issuedInvoice();

        $this->client->request('GET', $this->path($id).'/pdf/current');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('au 07/10/2026', (string) $this->client->getResponse()->getContent());
    }

    public function testACreditNotePrintsNoDueDayNorTermsWhichOnlyAnInvoiceHas(): void
    {
        // A credit note is owed by the company, not paid by a day: « Échéance » on it read as a bill.
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $id = $this->issuedInvoice();
        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $this->path($id).'/pdf/current');
        $invoice = (string) $this->client->getResponse()->getContent();
        $this->client->request('GET', $this->path($creditId).'/pdf/current');
        $credit = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('<dt>Échéance</dt>', $invoice);
        self::assertStringContainsString('<dt>Paiement</dt>', $invoice);
        self::assertStringNotContainsString('<dt>Échéance</dt>', $credit);
        self::assertStringNotContainsString('<dt>Paiement</dt>', $credit);
    }

    public function testADraftPrintsOnRequestAndAnIssuedInvoicePrintsAsItWasIssued(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');

        $this->client->request('GET', $this->path($id).'/pdf');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('content-type'));
        self::assertStringContainsString('invoice-'.$id.'.pdf', (string) $response->headers->get('content-disposition'));
        $draft = (string) $response->getContent();
        self::assertStringStartsWith('%PDF-', $draft);
        self::assertStringContainsString('BROUILLON', $draft);
        self::assertStringContainsString("1\u{a0}250,000", $draft);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file'), 'a draft is never stored');

        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $number = $this->stringAt($this->json(), 'number');
        $stored = $this->em()->getConnection()->fetchAssociative('SELECT f.original_name, f.mime, f.sha256 FROM file f JOIN invoice i ON i.pdf_file_id = f.id WHERE i.id = ?', [$id]);
        self::assertIsArray($stored, 'issuing stores the PDF as it was issued');
        self::assertSame([$number.'.pdf', 'application/pdf'], [$stored['original_name'], $stored['mime']]);

        $this->client->request('GET', $this->path($id).'/pdf');

        self::assertResponseIsSuccessful();
        $issued = (string) $this->client->getResponse()->getContent();
        self::assertSame($stored['sha256'], hash('sha256', $issued), 'the download is the stored file');
        self::assertStringContainsString($number, $issued);
        self::assertStringContainsString('Carthage Conseil', $issued);
        self::assertStringContainsString('Facture', $issued);
        self::assertStringNotContainsString('BROUILLON', $issued);

        $this->client->request('GET', $this->path(self::ABSENT).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('POST', '/api/auth/logout');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testADesignIsTriedOnTheLatestInvoiceAsAPictureAndNothingIsStored(): void
    {
        $this->signedIn(['company.read', 'company.settings', 'invoice.read', 'invoice.write']);
        $preview = $this->companyPath().'/invoice-design-preview';

        $this->getJson($preview);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('nothing_to_preview', $this->stringAt($this->json(), 'detail'), 'a company with no invoice yet is told so, not taken for a stranger');

        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->client->request('GET', $preview.'?layout=modern&accent=%231F6FEB');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('image/png', $response->headers->get('content-type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
        $picture = (string) $response->getContent();
        self::assertStringStartsWith("\x89PNG", $picture);
        foreach (['<body class="layout-modern">', '--accent: #1f6feb;', 'APERÇU', 'Carthage Conseil', "1\u{a0}250,000"] as $shown) {
            self::assertStringContainsString($shown, $picture);
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file'), 'a preview is never stored');

        // Left out, the company's own design stands.
        $this->sendJson('PUT', $this->companyPath().'/settings/document.layout', ['level' => 'company', 'value' => 'compact']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $preview);
        self::assertStringContainsString('<body class="layout-compact">', (string) $this->client->getResponse()->getContent());

        // The logo's room is tried the same way, and the company's own stands for what is left out.
        $this->client->request('GET', $preview.'?logoWidth=60&logoHeight=25');
        self::assertStringContainsString('width: 60mm; height: 25mm; object-fit: contain;', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', $preview.'?logoWidth=60&logoHeight=25&logoProportions=free');
        self::assertStringContainsString('width: 60mm; height: 25mm; object-fit: fill;', (string) $this->client->getResponse()->getContent());
        $this->sendJson('PUT', $this->companyPath().'/settings/document.logo_width', ['level' => 'company', 'value' => 70]);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $preview.'?logoHeight=25');
        self::assertStringContainsString('width: 70mm; height: 25mm; object-fit: contain;', (string) $this->client->getResponse()->getContent());

        // So is the watermark: how strongly, how many times, how its copies sit and how far it turns.
        $this->client->request('GET', $preview.'?watermarkIntensity=marked&watermarkCopies=6&watermarkSpread=spread&watermarkTurn=45');
        $tried = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('color: rgba(207, 34, 46, .22);', $tried);
        self::assertStringContainsString('justify-content: center; transform: rotate(-45deg); }', $tried);
        self::assertStringContainsString('<div class="watermark watermark-many watermark-spread" style="font-size: 32pt">'.str_repeat('<span>APERÇU</span>', 6).'</div>', $tried);
        $this->sendJson('PUT', $this->companyPath().'/settings/document.watermark_copies', ['level' => 'company', 'value' => '3']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $preview);
        $saved = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<div class="watermark watermark-many watermark-grouped" style="font-size: 48pt">'.str_repeat('<span>APERÇU</span>', 3).'</div>', $saved);
        self::assertStringContainsString('translate(-50%, -50%) rotate(-30deg);', $saved, 'the turn the company has where the query leaves it out');

        $width = ['whole_number_between', ['min' => DocumentDesign::LOGO_WIDTH_MM_MIN, 'max' => DocumentDesign::LOGO_WIDTH_MM_MAX]];
        $height = ['whole_number_between', ['min' => DocumentDesign::LOGO_HEIGHT_MM_MIN, 'max' => DocumentDesign::LOGO_HEIGHT_MM_MAX]];
        $refusedAs = [
            '?layout=fancy' => ['layout', ['not_one_of', ['choices' => self::choicesOf(DocumentLayout::cases())]]],
            '?accent=red' => ['accent', ['invalid_value', []]],
            '?accent=%231f6feb;}body{display:none' => ['accent', ['invalid_value', []]],
            '?logoWidth=9' => ['logoWidth', $width],
            '?logoWidth=106' => ['logoWidth', $width],
            '?logoHeight=71' => ['logoHeight', $height],
            '?logoWidth=4.5' => ['logoWidth', $width],
            '?logoHeight=big' => ['logoHeight', $height],
            '?logoProportions=maybe' => ['logoProportions', ['not_one_of', ['choices' => 'keep, free']]],
            '?watermarkIntensity=loud' => ['watermarkIntensity', ['not_one_of', ['choices' => self::choicesOf(WatermarkIntensity::cases())]]],
            '?watermarkCopies=2' => ['watermarkCopies', ['not_one_of', ['choices' => implode(', ', DocumentWatermark::COPIES)]]],
            '?watermarkCopies=three' => ['watermarkCopies', ['not_one_of', ['choices' => implode(', ', DocumentWatermark::COPIES)]]],
            '?watermarkSpread=everywhere' => ['watermarkSpread', ['not_one_of', ['choices' => self::choicesOf(WatermarkSpread::cases())]]],
            '?watermarkTurn=60' => ['watermarkTurn', ['not_one_of', ['choices' => implode(', ', DocumentWatermark::TURNS)]]],
            '?watermarkTurn=thirty' => ['watermarkTurn', ['not_one_of', ['choices' => implode(', ', DocumentWatermark::TURNS)]]],
        ];
        foreach ($refusedAs as $refused => [$field, $refusal]) {
            $this->client->request('GET', $preview.$refused);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
            self::assertSame($refusal, $this->refusalOf($field), $refused);
        }
    }

    /**
     * The choices a refusal names, as the controller writes them: each value, in the enum's order.
     *
     * @param list<\BackedEnum> $cases
     */
    private static function choicesOf(array $cases): string
    {
        return implode(', ', \array_map(static fn (\BackedEnum $each): string => (string) $each->value, $cases));
    }

    public function testADesignPreviewAsksForTheSettingsAndForReadingInvoices(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sendJson('POST', '/api/auth/logout');
        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('settings@twes.local', 'password-1234', $company, ['company.settings'], 'settings-only');
        $this->login('settings@twes.local', 'password-1234');
        $this->client->request('GET', $this->companyPath().'/invoice-design-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->sendJson('POST', '/api/auth/logout');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('reader@twes.local', 'password-1234', $company, ['invoice.read'], 'reader');
        $this->login('reader@twes.local', 'password-1234');
        $this->client->request('GET', $this->companyPath().'/invoice-design-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAPaymentHolderRecordsAndDeletesPaymentsAndTheInvoiceSaysWhatIsStillDue(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($due);
        $payments = $this->path($id).'/payments';

        $this->postJson($payments, ['date' => $today, 'amount' => '100', 'method' => 'transfer', 'reference' => 'VIR-1', 'notes' => null]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->json();
        self::assertSame([$today, '100.000', 'transfer', 'VIR-1', null], [$first['date'], $first['amount'], $first['method'], $first['reference'], $first['notes']]);
        $firstId = $this->stringAt($first, 'id');
        $this->getJson($this->path($id));
        $remaining = bcsub($due, '100', 3);
        self::assertSame(['partially_paid', '100.000', $remaining], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountDue']]);
        self::assertSame([$firstId], array_column($this->arrayAt($this->json(), 'payments'), 'id'));

        $tomorrow = new \DateTimeImmutable($today)->modify('+1 day')->format('Y-m-d');
        $yesterday = new \DateTimeImmutable($today)->modify('-1 day')->format('Y-m-d');
        foreach ([
            'amount' => ['amount' => bcadd($remaining, '0.001', 3)],
            'amount ' => ['amount' => '0'],
            'amount  ' => ['amount' => '1.0001'],
            'date' => ['date' => $tomorrow],
            'date ' => ['date' => $yesterday],
            'method' => ['method' => 'bitcoin'],
        ] as $field => $change) {
            $this->postJson($payments, [...['date' => $today, 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null], ...$change]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode($change, \JSON_THROW_ON_ERROR));
            self::assertStringContainsString(trim($field), (string) $this->client->getResponse()->getContent());
        }

        $this->postJson($payments, ['date' => $today, 'amount' => $remaining, 'method' => 'cash', 'reference' => null, 'notes' => 'Au comptoir']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path($id));
        self::assertSame(['paid', $due, '0.000'], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountDue']]);
        self::assertEquals(2, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'payment.recorded'"));

        $this->sendJson('DELETE', $payments.'/'.$firstId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->effects(), 'a payment made of money gives no credit back: the page says it was deleted');
        $this->getJson($this->path($id));
        self::assertSame(['partially_paid', $remaining, '100.000'], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountDue']]);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'payment.deleted'");
        self::assertIsString($changes);
        self::assertEquals(['paymentId' => $firstId, 'date' => $today, 'amount' => '100.000', 'method' => 'transfer'], json_decode($changes, true), 'jsonb keeps the keys, not their order');

        $this->sendJson('DELETE', $payments.'/'.$firstId);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a payment is deleted once');
        $this->postJson($this->path(self::ABSENT).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft is not paid');
        self::assertSame(['invoice_not_issued_paid', []], $this->refusedWholeAs(), 'the reason it is said with');
    }

    public function testDuplicatingADocumentGivesANewDraftCarryingWhatWasTypedAndNothingItEarned(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $supply = self::dayOf($this->company, '-40 days');
        $this->postJson($this->path(), $this->invoice([
            'supplyDate' => $supply,
            'customerReference' => 'BC-77',
            'notesPrinted' => 'Merci de votre confiance.',
            'lines' => [['productId' => $this->productId, 'quantity' => '3']],
        ]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        $issued = $this->json();
        self::assertIsString($issued['number']);

        $this->postJson($this->path($id).'/duplicate', null);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $copy = $this->json();
        $copyId = $this->stringAt($copy, 'id');
        self::assertNotSame($id, $copyId);
        self::assertSame(
            ['invoice', 'draft', null, null, $this->customerId, 'BC-77', 'Merci de votre confiance.'],
            [$copy['type'], $copy['status'], $copy['number'], $copy['correctsInvoiceId'], $copy['customerId'], $copy['customerReference'], $copy['notesPrinted']],
            'a copy carries what was typed, and none of what issuing gave the original',
        );
        // A supply date is a fiscal claim about a day: copied from a month-old invoice it would be silently wrong.
        self::assertNull($copy['supplyDate']);
        self::assertSame(['3.000'], array_column($this->arrayAt($copy, 'lines'), 'quantity'));
        self::assertSame([$issued['total'], $issued['documentTaxComponentIds']], [$copy['total'], $copy['documentTaxComponentIds']], 'the same lines and taxes come to the same total');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'invoice.created' AND entity_id = ?", [$copyId]));

        // The original is untouched by having been copied.
        $this->getJson($this->path($id));
        self::assertSame(['issued', $issued['number']], [$this->json()['status'], $this->json()['number']]);

        // A draft copies as readily as an issued document: the point is the typing, not the state.
        $this->postJson($this->path($copyId).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a credit note belongs to the invoice it corrects; a copy of it would correct it twice');
        self::assertSame(['credit_note_not_duplicated', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path(self::ABSENT).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testACreditNoteTakesWhatItCorrectsOffWhatItsInvoiceStillHasDue(): void
    {
        $other = $this->customer('CLI-0002', 'standard')->getId()->toRfc4122();
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        $number = static fn (int $sequence): string => \sprintf('AV-%s-%s-%05d', substr($today, 0, 4), substr($today, 5, 2), $sequence);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        $invoice = $this->json();
        $due = $this->stringAt($invoice, 'amountDue');
        self::assertIsNumeric($due);
        foreach (['no reason' => [], 'a blank reason' => ['creditNoteReason' => " \n "], 'a reason too long' => ['creditNoteReason' => str_repeat('a', 501)]] as $case => $body) {
            $this->postJson($this->path($id).'/credit-notes', $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertStringContainsString('creditNoteReason', (string) $this->client->getResponse()->getContent(), $case);
        }
        self::assertEquals(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM invoice WHERE document_type = 'credit_note'"), 'a refused credit note leaves nothing behind');

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => ' Retour de deux portables ']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->json();
        $creditId = $this->stringAt($credit, 'id');
        self::assertSame(['credit_note', 'draft', null, $id, $this->customerId, 'Retour de deux portables'], [$credit['type'], $credit['status'], $credit['number'], $credit['correctsInvoiceId'], $credit['customerId'], $credit['creditNoteReason']]);
        self::assertSame(['-'.$this->stringAt($invoice, 'total'), $invoice['documentTaxComponentIds'], ['2.000']], [$this->stringAt($credit, 'total'), $credit['documentTaxComponentIds'], array_column($this->arrayAt($credit, 'lines'), 'quantity')], 'a credit note starts as the whole invoice, negative');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'invoice.created' AND entity_id = ?", [$creditId]));

        $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'customerId' => $other, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a credit note goes to its invoice\'s customer');
        self::assertStringContainsString('customerId', (string) $this->client->getResponse()->getContent());
        $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        self::assertResponseIsSuccessful();

        $this->postJson($this->path($creditId).'/issue', null);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['issued', $number(1)], [$this->json()['status'], $this->json()['number']]);
        $credited = $this->stringAt($this->json(), 'amountDue');
        $this->client->request('GET', $this->path($creditId).'/pdf');
        $printed = (string) $this->client->getResponse()->getContent();
        $issuedOn = new \DateTimeImmutable($this->stringAt($invoice, 'issueDate'))->format('d/m/Y');
        self::assertStringContainsString(\sprintf('Avoir sur la facture <bdi>%s</bdi> du <bdi>%s</bdi>', $this->stringAt($invoice, 'number'), $issuedOn), $printed, 'the number and date of the invoice it corrects (EN 16931 BG-3)');
        self::assertStringContainsString("Motif\u{00A0}: <bdi>Retour de deux portables</bdi>", $printed);
        self::assertStringStartsWith('-', $credited);
        $credited = ltrim($credited, '-');
        self::assertIsNumeric($credited);
        $remaining = bcsub($due, $credited, 3);
        $this->getJson($this->path($id));
        self::assertSame(['partially_paid', '0.000', $credited, $remaining], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountCredited'], $this->json()['amountDue']]);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'invoice.credited'");
        self::assertIsString($changes);
        self::assertEquals(['creditNoteId' => $creditId, 'number' => $number(1), 'amount' => $credited], json_decode($changes, true));

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $secondId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($secondId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the whole invoice again is more than it still has due');
        self::assertStringContainsString('amountDue', (string) $this->client->getResponse()->getContent());
        $this->getJson($this->path($id));
        self::assertSame([$credited, $remaining], [$this->json()['amountCredited'], $this->json()['amountDue']]);

        $this->sendJson('PUT', $this->path($secondId), $this->invoice(['version' => $this->storedVersion('invoice', $secondId), 'documentTaxComponentIds' => [], 'lines' => [['description' => 'Geste commercial', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => []]]]));
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($secondId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([$number(2), '-100.000'], [$this->json()['number'], $this->json()['amountDue']], 'the refused issue gave its number back');
        $remaining = bcsub($remaining, '100', 3);
        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => $remaining, 'method' => 'transfer']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000', bcadd($credited, '100', 3)], [$this->json()['status'], $this->json()['amountDue'], $this->json()['amountCredited']], 'credits and payments settle an invoice together');

        $this->postJson($this->path($creditId).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a credit note is not credited');
        self::assertSame(['credit_note_not_credited', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($creditId).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a credit note is not paid');
        self::assertSame(['credit_note_not_paid', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft is not credited');
        self::assertSame(['credit_note_of_draft', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path(self::ABSENT).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A merge leaves an issued invoice on the customer it printed, and its credit note goes to that same customer: it is
     * issued, as the only correction an issued invoice has, in the language the customer's settings, handed to the
     * customer kept, still say.
     */
    public function testAnIssuedInvoiceOfACustomerMergedAwayIsStillCredited(): void
    {
        $kept = $this->customer('CLI-0002', 'standard')->getId()->toRfc4122();
        $merged = $this->customerId;
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company, customerId: Uuid::fromString($merged)), 'document.language', SettingLevel::Customer, 'en', null);
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'customer.read', 'customer.write', 'customer.remove']);
        $this->stepUp('password-1234');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        self::assertSame('en', $this->json()['language']);
        $this->postJson($this->companyPath().'/record-merges', ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/issue', null);

        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame(['issued', $merged, 'en'], [$this->json()['status'], $this->json()['customerId'], $this->json()['language']]);
        $this->getJson($this->path($id));
        self::assertSame('0.000', $this->json()['amountDue'], 'the whole invoice credited');
    }

    public function testTheCreditNotesOfEveryLineOfAWithheldInvoiceCloseIt(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = fn (): array => ['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '505', 'taxComponentIds' => [$this->taxId('TVA19')]];
        $taxes = [$this->taxId('TIMBRE'), $this->taxId('RS1')];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => $taxes, 'lines' => [$line(), $line()]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);

        // 1010 net, VAT 191.900: RS1 withholds 1 % of 1201.900, which is 12.019, and the stamp adds 1.000 outside it.
        self::assertSame(['1202.900', '1190.881'], [$this->json()['total'], $this->json()['amountDue']]);

        // The stamp is given back once, by the credit note completing the invoice (docs/fiscal/TN.md § 4a), so both
        // halves keep it and only the second gives it back. Each half comes to 6.0095 withheld of its own: the first
        // rounds that away, the second takes the 6.009 still left.
        foreach (['-594.940', '-595.941'] as $due) {
            $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => $taxes, 'lines' => [$line()]]));
            self::assertResponseIsSuccessful();
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($due, $this->json()['amountDue'], 'a credit note withholds as its invoice did, whatever its own total');
        }

        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']], 'the credit notes of every line close the invoice');
    }

    /**
     * A credit note gives back what its invoice charged, under the regime that invoice was issued in: an invoice charged
     * VAT before its company moved to the forfaitaire regime is still corrected with that VAT, saved and issued; a tax
     * the invoice never charged is still refused by the regime as it stands.
     */
    public function testACreditNoteKeepsTheTaxesItsInvoiceChargedAfterARegimeChange(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = fn (array $taxes): array => ['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => $taxes];
        $issued = function (array $taxes) use ($line): string {
            $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line($taxes)]]));
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/issue', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $credited = function (string $invoice, array $taxes) use ($line): string {
            $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [$line($taxes)]]));

            return $creditId;
        };
        $charged = $issued([$this->taxId('TVA19')]);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/B/M/000'], addressLine1: 'Rue de Marseille', postalCode: '1000', city: 'Tunis', vatRegime: 'forfaitaire'), self::heldNow());
        $this->em()->flush();

        $creditId = $credited($charged, [$this->taxId('TVA19')]);
        self::assertResponseIsSuccessful('the VAT its invoice charged stays on the credit note');
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('-119.000', $this->json()['amountDue']);

        $credited($issued([]), [$this->taxId('TVA19')]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'VAT its invoice never charged');
        self::assertStringContainsString('lines[0].taxComponentIds: The forfaitaire regime does not charge TVA19.', (string) $this->client->getResponse()->getContent());
    }

    public function testPaymentsNeedPaymentWriteAndStayInTheirCompany(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();

        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'recording a payment needs payment.write');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM payment'));

        $globex = $this->createCompany('Globex');
        $this->createUser('globex@twes.local', 'password-1234', $globex, ['invoice.read', 'payment.write'], 'member');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('globex@twes.local', 'password-1234');
        $this->postJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$id.'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s invoice');
        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a company the user is not a member of');
    }

    public function testAChequeDatedAheadIsReceivedDepositedAndCashedIntoAPaymentWhileTheInvoiceStaysDue(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        $ahead = new \DateTimeImmutable($today)->modify('+40 days')->format('Y-m-d');
        $id = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($due);
        $instruments = $this->path($id).'/instruments';

        $this->postJson($instruments, ['kind' => 'check', 'amount' => '100', 'dueOn' => $ahead, 'bank' => 'BT', 'number' => 'CHQ-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $cheque = $this->json();
        self::assertSame(['check', '100.000', $ahead, 'BT', 'CHQ-1', 'held', null, null], [$cheque['kind'], $cheque['amount'], $cheque['dueOn'], $cheque['bank'], $cheque['number'], $cheque['status'], $cheque['settledOn'], $cheque['paymentId']]);
        $chequeId = $this->stringAt($cheque, 'id');
        $this->getJson($this->path($id));
        self::assertSame(['issued', '0.000', $due, []], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountDue'], $this->json()['payments']], 'an instrument is not money');
        $this->getJson($instruments);
        self::assertSame([$chequeId], array_column($this->json(), 'id'));

        $this->postJson($instruments, ['kind' => 'draft', 'amount' => bcadd($due, '0.001', 3), 'dueOn' => $ahead]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'more than is due');
        self::assertStringContainsString('amount', (string) $this->client->getResponse()->getContent());
        $this->postJson($instruments, ['kind' => 'cheque', 'amount' => '1', 'dueOn' => $ahead]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a kind that is none');
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '1', 'dueOn' => '2001-01-01']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'before the issue day');
        self::assertStringContainsString('dueOn', (string) $this->client->getResponse()->getContent());

        $this->postJson($instruments.'/'.$chequeId.'/deposit', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('deposited', $this->json()['status']);
        $this->postJson($instruments.'/'.$chequeId.'/deposit', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'deposited once');
        self::assertSame(['instrument_deposited_already', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'payment_instrument', 'ids' => [$chequeId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a deposited one stays as the record, as a stranger\'s would');

        $this->postJson($instruments.'/'.$chequeId.'/cash', null);
        self::assertSame([], $this->effects('invoice.kept_on_credit'), 'the invoice took the whole of it');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $cashed = $this->json();
        self::assertSame(['cashed', $today], [$cashed['status'], $cashed['settledOn']]);
        $this->getJson($this->path($id));
        $paid = $this->arrayAt($this->json(), 'payments');
        self::assertSame(['partially_paid', '100.000', bcsub($due, '100', 3)], [$this->json()['status'], $this->json()['amountPaid'], $this->json()['amountDue']]);
        self::assertSame([[$today, '100.000', 'check', 'CHQ-1', $cashed['paymentId']]], \array_map(static fn (mixed $payment): array => \is_array($payment) ? [$payment['date'], $payment['amount'], $payment['method'], $payment['reference'], $payment['id']] : [], $paid));
        $this->sendJson('DELETE', $this->path($id).'/payments/'.$this->stringAt($cashed, 'paymentId'));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'the payment that cashed a cheque is kept');
        self::assertSame(['payment_kept_cashed', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertEquals(3, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action IN ('instrument.received', 'instrument.deposited', 'instrument.cashed')"), 'a refused step leaves no trace');
    }

    /**
     * Audit 2026-10-06, A-F6 (docs/SPEC.md § 7, 2026-10-06 22:11): a cheque cashed after other money covered its invoice
     * pays what is still due, and the rest is the customer's, on account; it is never stuck.
     */
    public function testAChequeCashedOnAnInvoiceOtherMoneyCoveredPaysWhatIsLeftAndPutsTheRestOnAccount(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write', 'customer.read']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($due);
        $instruments = $this->path($id).'/instruments';
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '100', 'dueOn' => $today, 'bank' => 'BT', 'number' => 'CHQ-9']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $cheque = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '25', 'dueOn' => $today, 'bank' => 'BT', 'number' => 'CHQ-10']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $second = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments.'/'.$cheque.'/deposit', null);
        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => bcsub($due, '40', 3), 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($instruments.'/'.$cheque.'/cash', null);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('cashed', $this->json()['status']);
        self::assertSame([['kind' => 'invoice.kept_on_credit', 'id' => $id, 'params' => ['amount' => '60.000']]], $this->effects('invoice.kept_on_credit'), 'whoever cashed it hears what went on account');
        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']], 'the cheque paid the 40 still due');
        self::assertSame([bcsub($due, '40', 3), '40.000'], array_column($this->arrayAt($this->json(), 'payments'), 'amount'));
        $this->getJson($this->companyPath().'/customers/'.$this->customerId.'/credit-balance');
        self::assertSame(['60.000', ['overpayment']], [$this->json()['balance'], array_column($this->arrayAt($this->json(), 'entries'), 'kind')], 'the 60 left over is on account');

        // The second cheque, on the now paid invoice: none of it is due, all of it goes on account.
        $this->postJson($instruments.'/'.$second.'/cash', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertNull($this->json()['paymentId'], 'nothing was due, so no payment');
        self::assertSame([['kind' => 'invoice.kept_on_credit', 'id' => $id, 'params' => ['amount' => '25.000']]], $this->effects('invoice.kept_on_credit'), 'all of it went on account');
        $this->getJson($this->companyPath().'/customers/'.$this->customerId.'/credit-balance');
        self::assertSame('85.000', $this->json()['balance']);
    }

    public function testAnUnpaidInstrumentLeavesNoPaymentAndAHeldOneIsTakenOut(): void
    {
        // company.read, as every role holds it: putting back reads the company's removals.
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'invoice.credit', 'payment.write', 'payment.remove']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        $instruments = $this->path($id).'/instruments';

        $this->postJson($instruments, ['kind' => 'draft', 'amount' => $due, 'dueOn' => $today, 'number' => 'TR-9']);
        $traite = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments.'/'.$traite.'/unpaid', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['unpaid', $today, null], [$this->json()['status'], $this->json()['settledOn'], $this->json()['paymentId']]);
        $this->getJson($this->path($id));
        self::assertSame(['issued', $due, []], [$this->json()['status'], $this->json()['amountDue'], $this->json()['payments']]);

        $this->postJson($instruments, ['kind' => 'check', 'amount' => $due, 'dueOn' => $today]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'what came back unpaid promises nothing');
        $held = $this->stringAt($this->json(), 'id');
        $row = fn (): array => $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM payment_instrument WHERE id = ?', [$held]);
        $before = $row();
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'payment_instrument', 'ids' => [$held]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->json();
        self::assertSame([], $row(), 'a held one entered by mistake is taken out of the portfolio');
        $this->getJson($instruments);
        self::assertSame([$traite], array_column($this->json(), 'id'));
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'payment_instrument', 'ids' => [$held]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson($this->companyPath().'/record-removals/'.$this->stringAt($removal, 'id').'/restore', null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $row(), 'put back within the day, as it was');
        $this->getJson($this->path($id));
        self::assertSame(['issued', $due, []], [$this->json()['status'], $this->json()['amountDue'], $this->json()['payments']], 'an instrument is still not money');
    }

    public function testAHeldChequePutBackFromTheBinNeverPromisesMoreThanTheInvoiceStillOwes(): void
    {
        // The cap is checked when an instrument is received; the bin put one back without it, so the portfolio could
        // hold two cheques for one debt.
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'invoice.credit', 'payment.write', 'payment.remove']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        $instruments = $this->path($id).'/instruments';
        $this->postJson($instruments, ['kind' => 'check', 'amount' => $due, 'dueOn' => $today, 'number' => 'CHQ-1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->stringAt($this->json(), 'id');
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'payment_instrument', 'ids' => [$first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments, ['kind' => 'check', 'amount' => $due, 'dueOn' => $today, 'number' => 'CHQ-2']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'the first one out, the whole amount is free again');
        $second = $this->stringAt($this->json(), 'id');

        $this->postJson($this->companyPath().'/record-removals/'.$removal.'/restore', null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'restore_conflict', 'table' => 'payment_instrument'], $this->json());
        $this->getJson($instruments);
        self::assertSame([$second], array_column($this->json(), 'id'), 'refused whole: the first stays in the bin');

        // Once the second is out, the first fits again and comes back.
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'payment_instrument', 'ids' => [$second]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->companyPath().'/record-removals/'.$removal.'/restore', null);
        self::assertResponseIsSuccessful();
        $this->getJson($instruments);
        self::assertSame([$first], array_column($this->json(), 'id'));
    }

    public function testInstrumentsNeedPaymentWriteToChangeAndStayInTheirCompany(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();

        $this->postJson($this->path($id).'/instruments', ['kind' => 'check', 'amount' => '1', 'dueOn' => $today]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'receiving one needs payment.write');
        $this->getJson($this->path($id).'/instruments');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json());
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM payment_instrument'));

        $globex = $this->createCompany('Globex');
        $this->createUser('globex@twes.local', 'password-1234', $globex, ['invoice.read', 'payment.write'], 'member');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('globex@twes.local', 'password-1234');
        $this->postJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$id.'/instruments', ['kind' => 'check', 'amount' => '1', 'dueOn' => $today]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s invoice');
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$id.'/instruments');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor is it listed');
    }

    public function testThePortfolioListsTheCompanysInstrumentsByDueDayNarrowedByStatusAndPagedInItsOwnCompany(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        $near = new \DateTimeImmutable($today)->modify('+2 days')->format('Y-m-d');
        $far = new \DateTimeImmutable($today)->modify('+10 days')->format('Y-m-d');
        $id = $this->issuedInvoice();
        $number = $this->em()->getConnection()->fetchOne('SELECT number FROM invoice WHERE id = ?', [$id]);
        $instruments = $this->path($id).'/instruments';
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '100', 'dueOn' => $far, 'bank' => 'BT', 'number' => 'CHQ-A']);
        $this->postJson($instruments, ['kind' => 'draft', 'amount' => '50', 'dueOn' => $near, 'number' => 'TR-B']);
        $traite = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments.'/'.$traite.'/deposit', null);
        self::assertResponseIsSuccessful();
        $portfolio = $this->companyPath().'/instruments';
        $numbers = fn (): array => array_column($this->jsonList(), 'number');

        $this->getJson($portfolio);
        self::assertResponseIsSuccessful();
        self::assertSame(['TR-B', 'CHQ-A'], $numbers(), 'the nearest due day first');
        self::assertSame(
            ['invoiceId' => $id, 'invoiceNumber' => $number, 'customerName' => $this->jsonList()[1]['customerName'], 'currency' => 'TND', 'kind' => 'check', 'amount' => '100.000', 'dueOn' => $far, 'bank' => 'BT', 'status' => 'held'],
            array_intersect_key($this->jsonList()[1], array_flip(['invoiceId', 'invoiceNumber', 'customerName', 'currency', 'kind', 'amount', 'dueOn', 'bank', 'status'])),
        );
        self::assertNotSame('', $this->jsonList()[1]['customerName']);

        $this->getJson($portfolio.'?order[dueOn]=desc');
        self::assertSame(['CHQ-A', 'TR-B'], $numbers());
        $this->getJson($portfolio.'?order[amount]=asc');
        self::assertSame(['TR-B', 'CHQ-A'], $numbers());
        $this->getJson($portfolio.'?status=open');
        self::assertSame(['TR-B', 'CHQ-A'], $numbers(), 'held and deposited are both still open');
        $this->getJson($portfolio.'?status=all');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'every status is what leaving it out lists');
        $this->getJson($portfolio.'?status=held');
        self::assertSame(['CHQ-A'], $numbers());
        $this->getJson($portfolio.'?status=deposited');
        self::assertSame(['TR-B'], $numbers());
        $this->getJson($portfolio.'?status=cashed');
        self::assertSame([], $numbers());
        $this->getJson($portfolio.'?status=settled');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a status that is none');

        // Combined (docs/SPEC.md § 7, 2026-10-06): the values of one filter are OR'd, different filters AND'd, and
        // « open » is one more value standing for held and deposited.
        $stranger = '018f0000-0000-7000-8000-000000000000';
        foreach ([
            'status[]=held&status[]=deposited' => ['TR-B', 'CHQ-A'],
            'status[]=held&status[]=cashed' => ['CHQ-A'],
            'status[]=open&status[]=cashed' => ['TR-B', 'CHQ-A'],
            'status[]=cashed&status[]=unpaid' => [],
            'kind[]=check' => ['CHQ-A'],
            'kind[]=draft' => ['TR-B'],
            'kind[]=check&kind[]=draft' => ['TR-B', 'CHQ-A'],
            'status[]=held&kind[]=draft' => [],
            'customerId[]='.$this->customerId => ['TR-B', 'CHQ-A'],
            'customerId[]='.$stranger => [],
            'customerId[]='.$stranger.'&customerId[]='.$this->customerId => ['TR-B', 'CHQ-A'],
            'dueOn[from]='.$near.'&dueOn[to]='.$near => ['TR-B'],
            'dueOn[from]='.$far => ['CHQ-A'],
            'dueOn[to]='.$today => [],
            'amount[min]=60' => ['CHQ-A'],
            'amount[max]=60' => ['TR-B'],
            'amount[min]=50&amount[max]=100' => ['TR-B', 'CHQ-A'],
            'amount[min]=100.001' => [],
            'status[]=held&status[]=deposited&kind[]=check&amount[min]=60&dueOn[from]='.$far => ['CHQ-A'],
        ] as $query => $expected) {
            $this->getJson($portfolio.'?'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertSame($expected, $numbers(), $query);
        }
        foreach (['kind[]=cheque', 'kind=cheque', 'customerId[]=nope', 'dueOn[from]=soon', 'dueOn[to]=2026-02-30', 'amount[min]=abc', 'amount[max]=-1', 'status[]=open&status[]=settled'] as $refused) {
            $this->getJson($portfolio.'?'.$refused);
            $this->assertFilterRefused($refused);
        }

        // Cashed, a traite leaves what is open and stays in the record.
        $this->postJson($instruments.'/'.$traite.'/cash', null);
        self::assertResponseIsSuccessful();
        $this->getJson($portfolio);
        self::assertSame(['TR-B', 'CHQ-A'], $numbers(), 'left out, every status is listed');
        $this->getJson($portfolio.'?status=open');
        self::assertSame(['CHQ-A'], $numbers(), 'a cashed one is no longer open');
        $this->getJson($portfolio.'?status=cashed');
        self::assertSame(['TR-B'], $numbers());

        $this->getJson($portfolio.'?itemsPerPage=1&page=2');
        self::assertSame(['CHQ-A'], $numbers());
        self::assertSame(2, $this->jsonPage()['totalItems'], 'the total is the whole, whatever the page');

        // Another company sees none of it, and a member without invoice.read is not told the portfolio exists.
        $globex = $this->createCompany('Globex');
        $this->createUser('globex@twes.local', 'password-1234', $globex, ['invoice.read'], 'member');
        $acme = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($acme);
        $this->createUser('cashier@twes.local', 'password-1234', $acme, ['payment.write'], 'cashier');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('globex@twes.local', 'password-1234');
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/instruments');
        self::assertSame([], $numbers());
        $this->getJson($portfolio);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'not a member of this company');
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('cashier@twes.local', 'password-1234');
        $this->getJson($portfolio);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'invoice.read reads it');
    }

    public function testAReaderOnlyReadsAndAnotherCompanysInvoiceIsNotFound(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $theirEstablishment = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($globex->getId())[0];
        $theirs = Invoice::create($globex, $theirEstablishment, $this->customer('CLI-0001', 'standard', company: $globex), new InvoiceHeader(), [], [], self::heldNow());
        $this->em()->persist($theirs);
        self::inATransaction(fn () => $this->em()->flush());
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read'], 'reader');
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => []]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a draft may have no line yet');
        $mine = $this->stringAt($this->json(), 'id');
        self::assertSame(['0.000', '0.000', '0.000', []], [$this->json()['total'], $this->json()['subtotalNet'], $this->json()['amountDue'], $this->json()['taxes']]);

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($mine));
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/invoice-options');
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path($mine), $this->invoice(['version' => $this->storedVersion('invoice', $mine)]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path(), $this->invoice());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path($mine).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->getJson($this->path($theirs->getId()->toRfc4122()));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('not-a-uuid'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->sendJson('POST', '/api/auth/logout');
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheHomeSummaryCostsTheSameStatementsWhateverTheInvoicesItAddsUp(): void
    {
        $this->signedIn(['invoice.read', 'invoice.summary.read', 'invoice.write', 'invoice.issue', 'payment.write', 'product.cost.read']);
        $this->issuedDueToday();
        $this->em()->clear();
        $few = $this->statementsFor($this->companyPath().'/invoice-summary');

        foreach (range(1, 6) as $ignored) {
            $this->issuedDueToday();
        }
        $this->em()->clear();
        $many = $this->statementsFor($this->companyPath().'/invoice-summary');

        self::assertSame($few, $many, 'seven invoices cost what one does: the database adds them up');
        // Measured 22, the session, the company's checks and the one read of the overdue bar's bounds included; raise it
        // only with a reason a person can read.
        self::assertLessThanOrEqual(22, $many);
    }

    public function testTheSummaryCountsWhatIsDueAndCollectedOnTheCompanysDayForAReader(): void
    {
        $globex = $this->createCompany('Globex');
        $this->createUser('summary-reader@twes.local', 'password-1234', $this->company, ['invoice.summary.read'], 'reader');
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        $id = $this->issuedInvoice();
        $total = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($total);
        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => '100', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sendJson('POST', '/api/auth/logout');
        $this->login('summary-reader@twes.local', 'password-1234');

        $this->getJson($this->companyPath().'/invoice-summary');

        self::assertResponseIsSuccessful();
        $summary = $this->json();
        $due = bcsub($total, '100', 3);
        self::assertSame(['TND', 3, $today, $due], [$summary['currency'], $summary['currencyScale'], $summary['today'], $summary['outstanding']]);
        $collected = $this->arrayAt($summary, 'collected');
        self::assertCount(6, $collected);
        self::assertSame(['month' => substr($today, 0, 7), 'amount' => '100.000'], $collected[5]);
        self::assertSame(['not_due', 'late_1', 'late_2', 'late_3', 'late_last'], array_column($this->arrayAt($summary, 'aging'), 'bucket'));
        self::assertSame([[], ['from' => 1, 'to' => 15], ['from' => 16, 'to' => 30], ['from' => 31, 'to' => 45], ['after' => 45]], array_column($this->arrayAt($summary, 'aging'), 'params'), 'each bracket carries the days its heading says');
        self::assertSame(['TVA19'], array_column($this->arrayAt($summary, 'vat'), 'code'));
        self::assertSame(1, array_sum(array_column($this->arrayAt($summary, 'aging'), 'count')), 'the one issued invoice, in whichever bucket its terms put it');

        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoice-summary');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheHomesMoneyCardsAreTheirOwnPermissionNotEveryInvoiceReaders(): void
    {
        // A role made to read invoices at the counter need not see the business's figures (C101).
        $this->signedIn(['invoice.read']);

        $this->getJson($this->companyPath().'/invoice-summary');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        foreach ([Role::ADMIN, Role::MEMBER, Role::CLERK, Role::ACCOUNTANT] as $role) {
            self::assertContains('invoice.summary.read', SeedPlatform::BUILT_IN_ROLES[$role], "the built-in $role keeps the cards it saw");
        }
    }

    public function testSwitchedOffTheModuleAnswersNotFoundAndKeepsItsInvoices(): void
    {
        $this->signedIn(['invoice.read', 'invoice.summary.read', 'invoice.write', 'company.read', 'company.settings']);
        $this->postJson($this->path(), $this->invoice());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->companyPath().'/invoice-summary');
        self::assertResponseIsSuccessful();

        // The accountant's files and the recurring invoices need the invoices, so they go first.
        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/invoices', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/invoice-options');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/invoice-summary');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/invoice-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the chips\' counts are the module\'s too');

        $this->sendJson('PUT', $this->companyPath().'/modules/invoices', ['enabled' => true]);
        $this->getJson($this->path());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->jsonList());
    }

    public function testTheListSortedByNumberCountsAsItsSeriesDoes(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $drafts = [];
        for ($each = 0; $each < 3; ++$each) {
            $this->postJson($this->path(), $this->invoice());
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $drafts[] = $this->stringAt($this->json(), 'id');
        }
        $this->assertSortedByNumber('invoice', $this->path(), $drafts);
    }

    public function testTheListIsAPageSearchedNarrowedAndSortedByTheApi(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $other = $this->customer('CLI-0002', 'standard')->getId()->toRfc4122();
        $day = fn (string $shift): string => self::dayOf($this->company, $shift);
        [$today, $yesterday, $tomorrow] = [$day('today'), $day('yesterday'), $day('tomorrow')];

        $this->issuedInvoice();
        $first = $this->stringAt($this->json(), 'number');
        $overdueId = $this->stringAt($this->json(), 'id');
        $this->issuedInvoice();
        $second = $this->stringAt($this->json(), 'number');
        // Issuing dates from the company's own day, so the one row that must read as overdue is made so in the
        // database: a due day in the past is exactly what the list asks about.
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the list reads it',
            'UPDATE invoice SET due_date = :due WHERE id = :id',
            ['due' => self::dayOf($this->company, '-3 days'), 'id' => $overdueId],
        );
        // A draft has no number and no customer snapshot: the words find it by its reference, or its customer's name today.
        $this->postJson($this->path(), $this->invoice([
            'customerId' => $other,
            'customerReference' => 'BC-4242',
            'lines' => [['productId' => $this->productId, 'quantity' => '1']],
        ]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->path());
        self::assertCount(3, $this->jsonList());
        self::assertSame(3, $this->jsonPage()['totalItems']);

        $this->getJson($this->path().'?itemsPerPage=2');
        self::assertCount(2, $this->jsonList());
        self::assertSame(3, $this->jsonPage()['totalItems']);

        foreach ([
            'q='.$first => [$first],
            'q='.strtolower($first) => [$first],
            'q=carthage' => [self::DRAFT, $second, $first],
            'q=BC-4242' => [self::DRAFT],
            'q=zzzz' => [],
            'status=draft' => [self::DRAFT],
            'status=issued' => [$second, $first],
            'customerId='.$other => [self::DRAFT],
            'order[number]=desc&itemsPerPage=1' => [$second],
            // The rule is the column's, not a status any document holds: the one whose due day has passed, and only it.
            'status=overdue' => [$first],
            // Combined (docs/SPEC.md § 7, 2026-10-06): the values of one filter are OR'd, different filters AND'd.
            'status[]=draft&status[]=overdue' => [self::DRAFT, $first],
            'status[]=draft&status[]=issued' => [self::DRAFT, $second, $first],
            'status[]=overdue&status[]=issued' => [$second, $first],
            'status[]=draft&status[]=overdue&customerId[]='.$other => [self::DRAFT],
            'documentType[]=invoice&documentType[]=credit_note' => [self::DRAFT, $second, $first],
            'customerId[]='.$other.'&customerId[]='.$this->customerId => [self::DRAFT, $second, $first],
            'issueDate[from]='.$today.'&issueDate[to]='.$today => [$second, $first],
            'issueDate[from]='.$tomorrow => [],
            'issueDate[to]='.$yesterday => [],
            'dueDate[to]='.$yesterday => [$first],
            'status=issued&totalGross[min]=0&amountDue[min]=0' => [$second, $first],
            'status=issued&totalGross[min]=999999' => [],
            'status=issued&amountDue[max]=0' => [],
            'status=issued&totalGross[max]=999999&amountDue[max]=999999' => [$second, $first],
        ] as $query => $numbers) {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            // A draft's number is null, so it is named rather than read as an empty column.
            $shown = \array_map(
                static fn (array $row): string => \is_string($row['number'] ?? null) ? $row['number'] : self::DRAFT,
                $this->jsonList(),
            );
            self::assertSame($numbers, $shown, $query);
        }

        foreach (['status=paid-ish', 'status[]=draft&status[]=paid-ish', 'documentType[]=receipt', 'customerId[]=nope', 'issueDate[from]=yesterday', 'dueDate[to]=2026-02-30', 'totalGross[min]=abc', 'amountDue[max]=1e3', 'totalGross[min]=-1'] as $refused) {
            $this->getJson($this->path().'?'.$refused);
            $this->assertFilterRefused($refused);
        }
    }

    /**
     * « Factures »'s chips say how many each would list (docs/SPEC.md § 7, 2026-09-26): under the same words, kind and
     * customer as the list, the status left out. Each count is checked against the list itself, so the two cannot
     * drift — overdue above all, which is a rule on the company's day and not a status any document holds.
     */
    public function testEachStatusChipCountsWhatItsFilterWouldList(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $other = $this->customer('CLI-0002', 'standard')->getId()->toRfc4122();
        $this->issuedInvoice();
        $overdueId = $this->issuedInvoice();
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the list reads it',
            'UPDATE invoice SET due_date = :due WHERE id = :id',
            ['due' => self::dayOf($this->company, '-3 days'), 'id' => $overdueId],
        );
        $this->postJson($this->path(), $this->invoice([
            'customerId' => $other,
            'customerReference' => 'BC-4242',
            'lines' => [['productId' => $this->productId, 'quantity' => '1']],
        ]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->companyPath().'/invoice-status-counts');
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->json()['all']);
        self::assertSame(['draft' => 1, 'issued' => 2, 'partially_paid' => 0, 'paid' => 0, 'cancelled' => 0, 'overdue' => 1], $this->json()['statuses']);

        $today = self::dayOf($this->company);
        foreach (['', 'q=carthage', 'q=BC-4242', 'documentType=credit_note', 'customerId='.$other, 'customerId[]='.$other.'&customerId[]='.$this->customerId, 'documentType[]=invoice&documentType[]=credit_note', 'issueDate[from]='.$today, 'totalGross[min]=0', 'dueDate[to]='.$today] as $filters) {
            $this->getJson($this->companyPath().'/invoice-status-counts?'.$filters);
            self::assertResponseIsSuccessful($filters);
            $counts = $this->json();
            $statuses = $counts['statuses'];
            self::assertIsArray($statuses);
            $this->getJson($this->path().'?'.$filters);
            self::assertSame($this->jsonPage()['totalItems'], $counts['all'], $filters);
            foreach (['draft', 'issued', 'overdue', 'partially_paid', 'paid', 'cancelled'] as $status) {
                $this->getJson($this->path().'?'.ltrim($filters.'&status='.$status, '&'));
                self::assertSame($this->jsonPage()['totalItems'], $statuses[$status], $filters.' '.$status);
            }
        }
    }

    public function testStatusCountsAreAReadersOnly(): void
    {
        $this->signedIn(['customer.read']);
        $this->getJson($this->companyPath().'/invoice-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testStatusCountsAreTheCompanysOwn(): void
    {
        $this->signedIn(['invoice.read']);
        $globex = $this->createCompany('Globex');
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoice-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A page of the list reads its rows' lines, taxes, products and payments together, so what it costs does not grow
     * with the rows it holds: the audit counted 183 statements for 25 rows and 858 for 100 (PF-07, SCL-02).
     */
    public function testAPageOfTheListCostsTheSameStatementsWhateverTheRowsItHolds(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = self::dayOf($this->company);
        // A product per document, so the identity map cannot hide a read per row; made before the first request,
        // which reboots the kernel and leaves the company detached.
        $products = [];
        foreach (range(1, 6) as $n) {
            $product = Product::create($this->company, 'ART-1'.$n, new ProductDetails('Article '.$n, null, ProductKind::Goods, '100'), $this->unit('C62'), null, [$this->tax('TVA19')->getId()], self::heldNow());
            $this->em()->persist($product);
            $products[$n] = $product->getId()->toRfc4122();
        }
        $this->em()->flush();
        foreach ($products as $n => $productId) {
            $lines = [['productId' => $productId, 'quantity' => '2'], ['productId' => $this->productId, 'quantity' => '1']];
            $this->postJson($this->path(), $this->invoice(['lines' => $lines]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            if ($n > 2) {
                $id = $this->stringAt($this->json(), 'id');
                $this->postJson($this->path($id).'/issue', null);
                self::assertResponseStatusCodeSame(Response::HTTP_OK);
                $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => '10', 'method' => 'cash', 'reference' => null, 'notes' => null]);
                self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            }
        }
        $this->em()->clear();

        $statements = [1 => $this->statementsForAPageOf($this->path(), 1), 6 => $this->statementsForAPageOf($this->path(), 6)];

        self::assertSame($statements[1], $statements[6], 'six rows cost what one does');
        // Measured 13 on 2026-09-24, the session and the company's checks included; the page itself is its count, its
        // ids, its rows and one statement per relation a row shows. 14 since 2026-09-25: whether the caller may read
        // the costs issued lines froze (product.cost.read) is one more membership read, once a page.
        // One more for the read of whether the person ended this session, made on every signed-in request. Two more for
        // the notes handing over the issued invoices' goods, once a page whatever its rows: whether the delivery notes
        // module is on, then the notes themselves (their sums only when a note delivers any). One more for whether the
        // company offers a draft's cancel only once its delete is refused (document.drafts_offer_cancel), once a page.
        // Two more for the company's fiscal choices its drafts are totalled under, where their VAT is rounded
        // (document.vat_rounding_point) and what a credit note does with its invoice's stamp (credit_note.stamp),
        // each read once a page.
        self::assertLessThanOrEqual(20, $statements[6]);
    }

    /**
     * At 1m invoices the page's count took 8.4 s: Doctrine's default count wraps the whole entity select, every column
     * of the invoice and its customer, in a SELECT DISTINCT and counts that. A list that is not fetch-joined counts ids.
     */
    public function testThePagesCountIsACountOfIdsAndNotASelectOfEveryColumn(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $this->postJson($this->path(), $this->invoice());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->em()->clear();

        $sql = $this->sqlForAPageOf($this->path());

        $counts = array_values(array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'COUNT(')));
        self::assertNotSame([], $counts, 'the page counts its rows');
        foreach ($counts as $count) {
            self::assertStringNotContainsString('SELECT DISTINCT', $count, 'the count does not wrap a select of the row');
            self::assertStringNotContainsString('customer_snapshot', $count, 'the count never reads the row\'s columns');
        }
    }

    /**
     * The cost each line of an answered invoice froze at issue.
     *
     * @param array<string, mixed> $body
     *
     * @return list<mixed>
     */
    private function costs(array $body): array
    {
        return array_column($this->arrayAt($body, 'lines'), 'unitCost');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<array-key, mixed>>
     */
    private function lines(array $body): array
    {
        return array_values(array_filter($this->arrayAt($body, 'lines'), \is_array(...)));
    }

    /**
     * A credit note's figures are negative, yet a person looking for « total from 100 » among invoices and credit notes
     * means its size: an amount interval reads the size of the figure, whatever its sign (audit 2026-10-06, G-13).
     */
    public function testAnAmountIntervalFindsACreditNoteByItsSizeNotItsSign(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $invoiceId = $this->issuedInvoice();
        $total = $this->stringAt($this->json(), 'total');
        $this->postJson($this->path($invoiceId).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertStringStartsWith('-', $this->stringAt($this->json(), 'total'), 'the whole invoice, negative');
        $creditDue = $this->stringAt($this->json(), 'amountDue');
        self::assertStringStartsWith('-', $creditDue, 'what the credit note still has to give back, negative');
        $creditDue = ltrim($creditDue, '-');
        $this->getJson($this->path($invoiceId));
        self::assertSame('0.000', $this->json()['amountDue'], 'the invoice is credited whole');
        $below = static fn (string $amount): string => Decimal::format(Decimal::of($amount)->sub(Decimal::of('0.001')), 3);

        $both = 'documentType[]=invoice&documentType[]=credit_note';
        foreach ([
            "totalGross[min]=$total" => [$creditId, $invoiceId],
            "totalGross[max]={$below($total)}" => [],
            "totalGross[min]=$total&totalGross[max]=$total" => [$creditId, $invoiceId],
            "amountDue[min]=$creditDue" => [$creditId],
            'amountDue[max]=0' => [$invoiceId],
        ] as $query => $ids) {
            $this->getJson($this->path().'?'.$both.'&'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertEqualsCanonicalizing($ids, array_column($this->jsonList(), 'id'), $query);
        }
    }

    /** Drafts and issues a one-line invoice; the response left to read is the issued invoice. */
    // The rows a person selected are downloaded by their ids, under nothing else.
    public function testTheSelectedInvoicesAreDownloadedByTheirIds(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $this->stepUp('password-1234');
        $issued = $this->issuedInvoice();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '3']]]));

        self::assertCount(2, $this->exportedFrom('?id[]='.$issued), 'the header and the one chosen');
        self::assertCount(3, $this->exportedFrom('?id[]='.$issued.'&id[]='.$draft));
        self::assertCount(4, $this->exportedFrom(''), 'chosen nothing, the whole list');
        $this->exportFile($this->companyPath().'/exports/invoices.csv?id[]=not-an-id');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    // Before a selection is exported, the API says what goes in and what cannot, each by its id, so that a row deleted
    // meanwhile, or another company's, is named rather than silently missing.
    public function testABulkCheckNamesEachSelectedInvoiceAndWhatCannotGoIn(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $this->stepUp('password-1234');
        $issued = $this->issuedInvoice();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $theirs = Invoice::create($globex, static::getContainer()->get(EstablishmentRepository::class)->ofCompany($globex->getId())[0], $this->customer('CLI-0001', 'standard', company: $globex), new InvoiceHeader(), [], [], self::heldNow());
        $this->em()->persist($theirs);
        self::inATransaction(fn () => $this->em()->flush());
        $their = $theirs->getId()->toRfc4122();

        $this->postJson($this->path().'/bulk-check', ['action' => 'export', 'ids' => [$issued, $draft, self::ABSENT, $issued, $their]]);

        self::assertResponseIsSuccessful();
        $rows = $this->arrayAt($this->json(), 'rows');
        self::assertSame([$issued, $draft, self::ABSENT, $their], array_column($rows, 'id'), 'in the order chosen, each once');
        self::assertSame(['included', 'included', 'skipped', 'skipped'], array_column($rows, 'outcome'));
        // Another company's invoice is as absent as one that never was: the answer says nothing of it.
        self::assertSame([null, null, 'not_found', 'not_found'], array_column($rows, 'reason'));
        self::assertSame(['Carthage Conseil', 'Carthage Conseil', null, null], array_column($rows, 'customerName'));
        $numbers = array_column($rows, 'number');
        self::assertNotNull($numbers[0]);
        self::assertSame([null, null, null], \array_slice($numbers, 1), 'a draft has no number yet, and an absent one nothing');
        self::assertSame([2, 2], [$this->json()['included'], $this->json()['skipped']]);
    }

    /** The selection a bulk action takes is the operator's limit, not a list page's size. */
    public function testABulkActionTakesWhatTheOperatorLetsASelectionHold(): void
    {
        $container = static::getContainer();
        $check = new CheckInvoicesInBulk($container->get(InvoiceRepository::class), $container->get(PaymentInstrumentRepository::class), $container->get(ClockInterface::class), new ParameterListLimits([ListLimits::SELECTION => 120]));
        $ids = static fn (int $count): array => \array_map(static fn (): Uuid => Uuid::v7(), range(1, $count));

        self::assertCount(101, $check->check($this->company, BulkAction::Export, $ids(101)), 'more than a page, within the limit');
        try {
            $check->check($this->company, BulkAction::Export, $ids(121));
            self::fail('121 invoices were checked.');
        } catch (InvalidInvoice $refused) {
            self::assertSame(['ids', 'selection_count', ['max' => 120]], [$refused->field, $refused->reason, $refused->params]);
        }
    }

    public function testABulkCheckRefusesAnUnknownActionMoreThanAPageAndNoIdsAndIsAReadersOnly(): void
    {
        $this->createUser('nobody@twes.local', 'password-1234', $this->company, [], 'nobody');
        $this->signedIn(['invoice.read']);

        $this->postJson($this->path().'/bulk-check', ['action' => 'shred', 'ids' => [self::ABSENT]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postJson($this->path().'/bulk-check', ['action' => 'export', 'ids' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        // Said on the selection with its limit, so the list says how many it takes rather than « could not be checked ».
        self::assertSame([['propertyPath' => 'ids', 'reason' => 'selection_count', 'params' => ['max' => $this->selectionMost()]]], $this->refusals());
        $many = \array_map(static fn (int $n): string => \sprintf('0192c3a4-0000-7000-8000-%012d', $n), range(0, $this->selectionMost()));
        $this->postJson($this->path().'/bulk-check', ['action' => 'export', 'ids' => $many]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'one more than the operator lets a selection hold');
        self::assertSame([['propertyPath' => 'ids', 'reason' => 'selection_count', 'params' => ['max' => $this->selectionMost()]]], $this->refusals());
        foreach (['not-an-id', '', '{'.self::ABSENT.'}', str_replace('-', '', self::ABSENT)] as $notAnId) {
            $this->postJson($this->path().'/bulk-check', ['action' => 'export', 'ids' => [$notAnId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, "\"$notAnId\" is written as no id is");
        }

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('nobody@twes.local', 'password-1234');
        $this->postJson($this->path().'/bulk-check', ['action' => 'export', 'ids' => [self::ABSENT]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a member who may not read invoices is answered as a stranger');
    }

    // A selection printed as one PDF holds each issued invoice once, in the order chosen. A draft and a cancelled one are
    // left out unless their own box asks for them, and then print under the watermark their own PDF carries.
    public function testTheSelectedInvoicesArePrintedAsOnePdfInTheOrderChosen(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $this->stepUp('password-1234');
        $first = $this->issuedInvoice();
        $second = $this->issuedInvoice();
        [$firstNumber, $secondNumber] = [$this->numberOf($first), $this->numberOf($second)];
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '3']]]));
        $cancelled = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($cancelled).'/cancel', null);
        self::assertResponseIsSuccessful();
        $ids = '?id[]='.$second.'&id[]='.$first.'&id[]='.$draft.'&id[]='.$cancelled.'&id[]='.$second;

        $pages = $this->printedFrom($ids);
        self::assertResponseHeaderSame('content-type', 'application/pdf');
        self::assertStringContainsString('attachment; filename=invoices.pdf', (string) $this->client->getResponse()->headers->get('content-disposition'));
        self::assertCount(2, $pages, 'each once, the draft and the cancelled one left out');
        self::assertStringContainsString($secondNumber, $pages[0]);
        self::assertStringContainsString($firstNumber, $pages[1]);
        self::assertStringNotContainsString('BROUILLON', implode('', $pages));

        $pages = $this->printedFrom($ids.'&drafts=1');
        self::assertCount(3, $pages);
        self::assertStringContainsString('BROUILLON', $pages[2]);
        self::assertStringNotContainsString('ANNULÉ', implode('', $pages), 'the drafts box does not bring a cancelled one');

        $pages = $this->printedFrom($ids.'&cancelled=1');
        self::assertCount(3, $pages);
        self::assertStringContainsString('ANNULÉE', $pages[2]);
        self::assertStringNotContainsString('BROUILLON', $pages[2]);

        self::assertCount(4, $this->printedFrom($ids.'&drafts=1&cancelled=1'));
    }

    /** « Annulé » agrees with « avoir », as « annulée » does with « facture ». */
    public function testACancelledCreditNoteIsStampedInItsOwnWords(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $this->stepUp('password-1234');
        $invoice = $this->issuedInvoice();
        $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $credit = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($credit).'/cancel', null);
        self::assertResponseIsSuccessful();

        $pages = implode('', $this->printedFrom('?id[]='.$credit.'&cancelled=1'));

        self::assertStringContainsString('ANNULÉ', $pages);
        self::assertStringNotContainsString('ANNULÉE', $pages);
    }

    public function testTheSelectedInvoicesArePrintedAsAZipOfOnePdfEach(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $this->stepUp('password-1234');
        $first = $this->issuedInvoice();
        $second = $this->issuedInvoice();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');

        $this->exportFile($this->companyPath().'/exports/invoices.zip?id[]='.$second.'&id[]='.$first.'&id[]='.$draft.'&drafts=1');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/zip');
        self::assertStringContainsString('attachment; filename=invoices.zip', (string) $this->client->getResponse()->headers->get('content-disposition'));
        $path = tempnam(sys_get_temp_dir(), 'twes-test-zip-');
        self::assertIsString($path);
        try {
            file_put_contents($path, $this->client->getInternalResponse()->getContent());
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path, \ZipArchive::RDONLY));
            $entries = [];
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);
                $entries[$name] = (string) $zip->getFromIndex($index);
            }
            $zip->close();
        } finally {
            unlink($path);
        }
        // Each file is named as its own PDF is, so a draft, which has no number yet, by its id.
        $names = [str_replace('/', '-', $this->numberOf($second)).'.pdf', str_replace('/', '-', $this->numberOf($first)).'.pdf', 'invoice-'.$draft.'.pdf'];
        self::assertSame($names, array_keys($entries));
        foreach ($entries as $contents) {
            self::assertStringStartsWith('%PDF-', $contents);
        }
        self::assertStringContainsString('BROUILLON', $entries['invoice-'.$draft.'.pdf']);
    }

    /**
     * A selection renders each draft it holds one by one (100 drafts took 37 s on a developer's machine), so it is printed
     * by the import worker: the request renders nothing and answers where to wait, and the worker reads the selection
     * again, as it stands when printed.
     */
    public function testAPrintedSelectionIsMadeByTheWorkerFromTheSelectionAsItStandsThen(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $this->stepUp('password-1234');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $renderer->rendered = [];

        $this->postJson($this->companyPath().'/exports/invoices.pdf?id[]='.$draft.'&drafts=1', null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        self::assertSame([], static::getContainer()->get(FakePdfRenderer::class)->rendered, 'nothing rendered inside the request');
        $file = $this->stringAt($this->json(), 'file');
        $waiting = $this->queued();
        self::assertCount(1, $waiting, 'the print waits for the worker');
        // Cancelled while it waits: the selection then holds nothing its boxes take.
        $this->postJson($this->path($draft).'/cancel', null);
        self::assertResponseIsSuccessful();
        $this->deliverLater($waiting);

        $this->client->request('GET', $file);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => '', 'reason' => 'nothing_to_print', 'params' => []]], $this->refusals());
        self::assertSame(0, $this->printedSelections(), 'nothing handed out, nothing recorded');
    }

    // An issued invoice prints the PDF kept when it was issued: bytes gone from the storage end the job as failed, so the
    // screen waiting on it stops, and nothing is handed out.
    public function testAPrintedSelectionWhoseStoredPdfIsGoneEndsAsFailed(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $issued = $this->issuedInvoice();
        $this->stepUp('password-1234');
        $key = $this->em()->getConnection()->fetchOne('SELECT f.storage_key FROM file f JOIN invoice i ON i.pdf_file_id = f.id WHERE i.id = ?', [$issued]);
        self::assertIsString($key);
        static::getContainer()->get(FileStorage::class)->delete($key);

        $this->postJson($this->companyPath().'/exports/invoices.pdf?id[]='.$issued, null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $id = $this->stringAt($this->json(), 'id');
        $file = $this->stringAt($this->json(), 'file');
        $this->deliverQueued();

        self::assertSame(['failed', 'failed'], array_values((array) $this->em()->getConnection()->fetchAssociative('SELECT status, reason FROM import_job WHERE id = ?', [$id])));
        $this->client->request('GET', $file);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->printedSelections(), 'nothing handed out, nothing recorded');
    }

    #[DataProvider('proofOrNone')]
    public function testAPrintedSelectionAsksForAStepUpIsRecordedAndNeedsSomethingToPrint(bool $proved): void
    {
        $this->createUser('nobody@twes.local', 'password-1234', $this->company, [], 'nobody');
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $issued = $this->issuedInvoice();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $pdf = $this->companyPath().'/exports/invoices.pdf';

        $this->postJson($pdf.'?id[]='.$issued, null);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));

        // What stops the print is said whether or not the proof was given: nobody proves who they are only to be told no.
        if ($proved) {
            $this->stepUp('password-1234');
        }
        $many = implode('&', \array_map(static fn (int $n): string => \sprintf('id[]=0192c3a4-0000-7000-8000-%012d', $n), range(0, $this->selectionMost())));
        // Each said as a violation with its reason, so the menu says what to change rather than to try again.
        $selection = ['propertyPath' => 'id', 'reason' => 'selection_count', 'params' => ['max' => $this->selectionMost()]];
        $nothing = ['propertyPath' => '', 'reason' => 'nothing_to_print', 'params' => []];
        foreach ([
            '?id[]='.$draft => ['only a draft, its box not ticked', $nothing],
            '?id[]='.self::ABSENT => ['nothing found', $nothing],
            '' => ['nothing chosen', $selection],
            '?id[]=not-an-id' => ['not an identifier', ['propertyPath' => 'id', 'reason' => 'invalid_value', 'params' => []]],
            '?'.$many => ['more than a list page', $selection],
        ] as $query => [$case, $refusal]) {
            $this->postJson($pdf.$query, null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame([$refusal], $this->refusals(), $case);
        }
        self::assertSame(0, $this->printedSelections(), 'nothing handed out, nothing recorded');

        if (!$proved) {
            $this->stepUp('password-1234');
        }
        $this->exportFile($pdf.'?id[]='.$issued);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->printedSelections());

        // Kept across the requests, so the renderer is still down when the worker prints the draft.
        $this->client->disableReboot();
        static::getContainer()->get(FakePdfRenderer::class)->failing = true;
        $this->exportFile($pdf.'?id[]='.$draft.'&drafts=1');
        static::getContainer()->get(FakePdfRenderer::class)->failing = false;
        $this->assertUnavailable(Unavailable::RENDERER);
        self::assertSame(1, $this->printedSelections(), 'a file not made is not recorded as handed out');

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('nobody@twes.local', 'password-1234');
        $this->postJson($pdf.'?id[]='.$issued, null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a member who may not read invoices is answered as a stranger');
    }

    public function testABulkCheckForAPdfNamesTheDraftsAndTheCancelledOnes(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $issued = $this->issuedInvoice();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '3']]]));
        $cancelled = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($cancelled).'/cancel', null);

        $this->postJson($this->path().'/bulk-check', ['action' => 'pdf', 'ids' => [$issued, $draft, $cancelled]]);

        self::assertResponseIsSuccessful();
        $rows = $this->arrayAt($this->json(), 'rows');
        self::assertSame(['included', 'skipped', 'skipped'], array_column($rows, 'outcome'));
        self::assertSame([null, 'draft', 'cancelled'], array_column($rows, 'reason'));
        self::assertSame([1, 2], [$this->json()['included'] ?? null, $this->json()['skipped'] ?? null]);
    }

    public function testABulkCheckToCashNamesWhatEachInvoiceReceivesAndWhatCannotBePaid(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write']);
        $today = $this->today();
        $open = $this->issuedInvoice();
        $due = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($due);
        $partial = $this->issuedInvoice();
        $this->postJson($this->path($partial).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $paid = $this->issuedInvoice();
        $this->postJson($this->path($paid).'/payments', ['date' => $today, 'amount' => $due, 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $held = $this->issuedInvoice();
        $this->postJson($this->path($held).'/instruments', ['kind' => 'check', 'amount' => '1', 'dueOn' => new \DateTimeImmutable($today)->modify('+40 days')->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path($this->issuedInvoice()).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $credit = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($credit).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '3']]]));
        $cancelled = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($cancelled).'/cancel', null);

        $rows = $this->cashPreview($today, [$open, $partial, $paid, $held, $credit, $draft, $cancelled]);

        self::assertSame([null, null, 'paid', 'instrument_held', 'credit_note', 'draft', 'cancelled'], array_column($rows, 'reason'));
        self::assertSame([$due, bcsub($due, '1', 3), null, null, null, null, null], array_column($rows, 'amount'), 'what is still due, nothing for a row skipped');
        self::assertSame([2, 5], [$this->json()['included'] ?? null, $this->json()['skipped'] ?? null]);

        $yesterday = new \DateTimeImmutable($today)->modify('-1 day')->format('Y-m-d');
        self::assertSame(['issued_after', 'issued_after'], array_column($this->cashPreview($yesterday, [$open, $partial]), 'reason'), 'a payment is dated from the issue day');

        $this->postJson($this->path().'/bulk-check', ['action' => 'pay', 'ids' => [$open], 'date' => new \DateTimeImmutable($today)->modify('+1 day')->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a payment is dated today at the latest');
        // Said under the day, as a single payment's is, so the dialog marks the field rather than « could not be checked ».
        self::assertSame([['propertyPath' => 'date', 'reason' => 'after_today', 'params' => []]], $this->refusals());
        $this->postJson($this->path().'/bulk-check', ['action' => 'pay', 'ids' => [$open], 'date' => '2026-13-45']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a day that is none');
    }

    public function testTheSelectedInvoicesAreCashedInOneRunEachForWhatIsDue(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'payment.write']);
        $today = $this->today();
        $first = $this->issuedInvoice();
        $second = $this->issuedInvoice();
        $this->postJson($this->path($second).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $rows = $this->cashPreview($today, [$first, $second]);
        $firstNumber = $this->stringAt($rows[0], 'number');
        [$firstDue, $secondDue] = [$this->stringAt($rows[0], 'amount'), $this->stringAt($rows[1], 'amount')];
        self::assertIsNumeric($firstDue);
        self::assertIsNumeric($secondDue);
        $total = bcadd($firstDue, $secondDue, 3);

        $body = ['method' => 'transfer', 'date' => $today, 'reference' => 'VIR-42', 'rows' => \array_map(static fn (array $row): array => ['id' => $row['id'], 'amount' => $row['amount']], $rows)];
        $this->postJson($this->path().'/bulk-payments', $body);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([2, $total], [$this->json()['recorded'] ?? null, $this->json()['total'] ?? null]);
        foreach ([$first, $second] as $id) {
            $this->getJson($this->path($id));
            self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']]);
            $last = $this->arrayAt($this->json(), 'payments');
            $last = end($last);
            self::assertIsArray($last);
            self::assertSame(['transfer', 'VIR-42', $today], [$last['method'], $last['reference'], $last['date']]);
        }
        self::assertSame(3, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'payment.recorded'"), 'each payment recorded on its invoice, as one by one');

        // The same run sent again, as a retry after a lost answer would: the invoices it paid are paid now, so the rows
        // no longer hold and nothing is paid twice. This is why the route needs no Idempotency-Key (a transition).
        $this->postJson($this->path().'/bulk-payments', $body);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => '', 'reason' => 'bulk_paid_since', 'params' => ['reference' => $firstNumber]]], $this->refusals());
        self::assertSame(3, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'payment.recorded'"), 'nothing recorded a second time');
    }

    public function testABulkPaymentIsRefusedWholeWhenAnInvoiceChangedSinceItsPreview(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'payment.write']);
        $today = $this->today();
        $first = $this->issuedInvoice();
        $second = $this->issuedInvoice();
        $seen = \array_map(static fn (array $row): array => ['id' => $row['id'], 'amount' => $row['amount']], $this->cashPreview($today, [$first, $second]));
        $this->postJson($this->path($second).'/payments', ['date' => $today, 'amount' => '1', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $body = ['method' => 'cash', 'date' => $today, 'reference' => null];
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => $seen]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $refused = $this->refusals();
        $now = $this->cashPreview($today, [$first, $second])[1];
        self::assertSame([['propertyPath' => '', 'reason' => 'bulk_due_changed', 'params' => ['reference' => $now['number'] ?? null, 'amount' => $now['amount'] ?? null]]], $refused, 'which invoice moved, and what it owes now');
        $this->getJson($this->path($first));
        self::assertSame('issued', $this->json()['status'], 'nothing recorded when one row no longer holds');

        $fresh = \array_map(static fn (array $row): array => ['id' => $row['id'], 'amount' => $row['amount']], $this->cashPreview($today, [$first, $second]));
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => [$fresh[0]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'a selection of one is its own selection');
        $third = $this->issuedInvoice();
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => [$fresh[1], ['id' => $third, 'amount' => '0.001']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an amount that is not what is due');
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => [$fresh[1], ['id' => self::ABSENT, 'amount' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an invoice that is not one to cash');
        self::assertSame([['propertyPath' => '', 'reason' => 'bulk_not_payable', 'params' => []]], $this->refusals());
        $held = $this->cashPreview($today, [$third])[0];
        $this->postJson($this->path($third).'/instruments', ['kind' => 'check', 'amount' => '1', 'dueOn' => new \DateTimeImmutable($today)->modify('+40 days')->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => [$fresh[1], ['id' => $third, 'amount' => $held['amount'] ?? null]]]);
        self::assertSame([['propertyPath' => '', 'reason' => 'bulk_instrument_held', 'params' => ['reference' => $held['number'] ?? null]]], $this->refusals(), 'a cheque taken for it meanwhile');
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => [$fresh[1]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testABulkPaymentRefusesAClosedDayABadBodyAndAMemberWhoMayNotRecordPayments(): void
    {
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read'], 'reader');
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'payment.write']);
        $today = $this->today();
        $id = $this->issuedInvoice();
        $row = ['id' => $id, 'amount' => $this->stringAt($this->json(), 'amountDue')];
        $body = ['method' => 'cash', 'date' => $today, 'reference' => null, 'rows' => [$row]];

        foreach ([
            'no rows' => ['rows' => []],
            'a method that is none' => ['method' => 'barter'],
            'no day' => ['date' => ''],
            'a day that is none' => ['date' => '2026-13-45'],
            'a reference too long' => ['reference' => str_repeat('R', 65)],
            'a row without its amount' => ['rows' => [['id' => $id]]],
            'a row that is no identifier' => ['rows' => [['id' => 'nope', 'amount' => '1']]],
        ] as $what => $change) {
            $this->postJson($this->path().'/bulk-payments', [...$body, ...$change]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $what);
        }
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => []]);
        self::assertSame([['propertyPath' => 'rows', 'reason' => 'selection_count', 'params' => ['max' => $this->selectionMost()]]], $this->refusals(), 'a selection the payment cannot take is said on it, with its limit');
        $this->postJson($this->path().'/bulk-payments', [...$body, 'rows' => array_fill(0, $this->selectionMost() + 1, $row)]);
        self::assertSame([['propertyPath' => 'rows', 'reason' => 'selection_count', 'params' => ['max' => $this->selectionMost()]]], $this->refusals(), 'more rows than a selection holds, with its limit');

        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $yesterday = new \DateTimeImmutable($today)->modify('-1 day');
        $company->closeThrough($yesterday, new \DateTimeImmutable($today), self::heldNow());
        $this->em()->flush();
        $this->postJson($this->path().'/bulk-payments', [...$body, 'date' => $yesterday->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a day of a closed period');
        $this->getJson($this->path($id));
        self::assertSame('issued', $this->json()['status']);

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($this->path().'/bulk-payments', $body);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a member who may not record payments meets the same answer as a stranger');
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string, mixed>> the rows of a check to cash on `$day`
     */
    private function cashPreview(string $day, array $ids): array
    {
        $this->postJson($this->path().'/bulk-check', ['action' => 'pay', 'ids' => $ids, 'date' => $day]);
        self::assertResponseIsSuccessful();

        $rows = [];
        foreach ($this->arrayAt($this->json(), 'rows') as $row) {
            self::assertIsArray($row);
            $keyed = [];
            foreach ($row as $key => $value) {
                self::assertIsString($key);
                $keyed[$key] = $value;
            }
            $rows[] = $keyed;
        }

        return $rows;
    }

    private function today(): string
    {
        return self::dayOf($this->company);
    }

    /** @return list<string> each page the fake renderer merged, in order */
    private function printedFrom(string $query): array
    {
        $this->exportFile($this->companyPath().'/exports/invoices.pdf'.$query);
        self::assertResponseIsSuccessful();
        $merged = $this->client->getInternalResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $merged);

        return explode("\n% next\n", $merged);
    }

    private function printedSelections(): int
    {
        $count = $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'export.downloaded' AND changes::text LIKE '%\"pdf\"%'");
        self::assertIsInt($count);

        return $count;
    }

    private function numberOf(string $id): string
    {
        $this->client->request('GET', $this->path($id));

        return $this->stringAt($this->json(), 'number');
    }

    public function testARefusedStepOfAnInvoiceSaysWhyBesideItsField(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'payment.write', 'customer.read']);
        $today = self::dayOf($this->company);
        $yesterday = self::dayOf($this->company, '-1 day');
        $this->postJson($this->path(), $this->invoice(['lines' => []]));
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an invoice of nothing');
        self::assertSame(['lines_required', []], $this->refusalOf('lines'));

        $id = $this->issuedInvoice();
        $this->getJson($this->path($id));
        $due = $this->stringAt($this->json(), 'amountDue');
        self::assertIsNumeric($due);
        /** @var array<string, array{string, array<string, string>, string, array{string, array<string, int|string>}}> $steps */
        $steps = [
            'nothing paid' => ['payments', ['date' => $today, 'amount' => '0'], 'amount', ['invalid_amount', ['decimals' => 3]]],
            'more than is due' => ['payments', ['date' => $today, 'amount' => bcadd($due, '1', 3)], 'amount', ['above_due', ['amount' => $due]]],
            'paid before it was issued' => ['payments', ['date' => $yesterday, 'amount' => '1'], 'date', ['on_or_after', ['day' => $today]]],
            'paid tomorrow' => ['payments', ['date' => self::dayOf($this->company, '+1 day'), 'amount' => '1'], 'date', ['after_today', []]],
            'a cheque beyond what is due' => ['instruments', ['kind' => 'check', 'dueOn' => $today, 'amount' => bcadd($due, '1', 3)], 'amount', ['above_uncovered', ['amount' => $due]]],
            'a cheque due before it was issued' => ['instruments', ['kind' => 'check', 'dueOn' => $yesterday, 'amount' => '1'], 'dueOn', ['on_or_after', ['day' => $today]]],
        ];
        foreach ($steps as $case => [$step, $body, $field, $refusal]) {
            $this->postJson($this->path($id).'/'.$step, 'payments' === $step ? ['method' => 'cash', ...$body] : $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame($refusal, $this->refusalOf($field), $case);
        }
        $this->postJson($this->path($id).'/payments', ['date' => $today, 'amount' => $due, 'method' => 'cash']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path($id).'/overpayments', ['date' => $yesterday, 'amount' => '5']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'paid beyond it before it was issued');
        self::assertSame(['on_or_after', ['day' => $today]], $this->refusalOf('date'));
        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a credit note says why');
        self::assertSame(['value_required', []], $this->refusalOf('creditNoteReason'));
    }

    /**
     * A sale in VAT suspension is made on the customer's purchase attestation (docs/fiscal/TN.md, Code de la TVA art. 11-I,
     * 18-II): its invoice keeps the number and the day. Whether it must hold one, and what it prints of it, wait on the
     * accountant: until then it is offered, kept and refused only where the customer's regime asks none.
     */
    public function testAnInvoiceKeepsThePurchaseAttestationItsCustomersRegimeAsksFor(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write']);
        $suspended = $this->customer('CLI-0009', 'suspended')->getId()->toRfc4122();
        $attestation = ['purchaseAttestationNumber' => " AT-2026/41\u{200B} ", 'purchaseAttestationDate' => '2026-11-02'];

        $this->postJson($this->path(), $this->invoice(['customerId' => $suspended, ...$attestation]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->json();
        $id = $this->stringAt($invoice, 'id');
        self::assertSame(['AT-2026/41', '2026-11-02'], [$invoice['purchaseAttestationNumber'], $invoice['purchaseAttestationDate']]);
        $this->getJson($this->path($id));
        self::assertSame(['AT-2026/41', '2026-11-02'], [$this->json()['purchaseAttestationNumber'], $this->json()['purchaseAttestationDate']], 'read again');

        // Half an attestation is none: each half refused where it is missing.
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'customerId' => $suspended, 'purchaseAttestationNumber' => 'AT-2026/41']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('value_required', $this->refusalOf('purchaseAttestationDate')[0]);
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'customerId' => $suspended, 'purchaseAttestationDate' => '2026-11-02']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('value_required', $this->refusalOf('purchaseAttestationNumber')[0]);
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'customerId' => $suspended, ...$attestation, 'purchaseAttestationDate' => '2026-02-30']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('not_a_date', $this->refusalOf('purchaseAttestationDate')[0]);

        // Sent back without one, the draft keeps none: nothing yet requires it.
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'customerId' => $suspended]));
        self::assertResponseIsSuccessful();
        self::assertSame([null, null], [$this->json()['purchaseAttestationNumber'], $this->json()['purchaseAttestationDate']]);

        // A customer whose regime asks none is refused one, on the number a form shows first.
        $this->postJson($this->path(), $this->invoice($attestation));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('no_purchase_attestation', $this->refusalOf('purchaseAttestationNumber')[0]);
    }

    public function testWhoReceivedTheGoodsIsNamedOnTheDraftPrintedOnTheIssuedInvoiceAndNeverChangedAfter(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $customer = $this->em()->find(Customer::class, Uuid::fromString($this->customerId)) ?? throw new \LogicException('no customer');
        $contact = Contact::create($customer, new ContactDetails('Ahmed', 'Ben Salah', null, null, null), false, self::heldNow());
        $elsewhere = $this->customer('CLI-0002', 'standard');
        $theirs = Contact::create($elsewhere, new ContactDetails('Someone', 'Else', null, null, null), false, self::heldNow());
        $this->em()->persist($contact);
        $this->em()->persist($theirs);
        self::inATransaction(fn () => $this->em()->flush());
        $ahmed = $contact->getId()->toRfc4122();
        $goods = [['productId' => $this->productId, 'quantity' => '1']];

        $this->getJson($this->companyPath().'/invoice-options/customers/'.$this->customerId.'/receivers');
        self::assertResponseIsSuccessful();
        self::assertSame([[$ahmed, 'Ahmed Ben Salah']], \array_map(static fn (array $row): array => [$row['contactId'] ?? null, $row['name'] ?? null], $this->jsonList()), 'the contacts an invoice offers, by name');

        $this->postJson($this->path(), $this->invoice(['lines' => $goods, 'receivedBy' => ['contactId' => $ahmed]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->json();
        $id = $this->stringAt($invoice, 'id');
        self::assertSame([['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], 'optional'], [$invoice['receivedBy'], $invoice['receiverRule']]);
        // A page of the list names who received but leaves the rule out, read one customer at a time; its search finds them.
        $this->getJson($this->path().'?q=ben%20salah');
        $rows = $this->jsonList();
        self::assertSame([$id], array_column($rows, 'id'), 'found by who received');
        self::assertSame([['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], null], [$rows[0]['receivedBy'] ?? 'missing', $rows[0]['receiverRule'] ?? null]);

        // The contact renamed since, the draft sent back as read keeps the name it copied rather than taking the new one.
        $renamed = $this->em()->find(Contact::class, $contact->getId()) ?? throw new \LogicException('no contact');
        $renamed->revise(new ContactDetails('Ahmed', 'Ben Salem', null, null, null), self::heldNow());
        $this->em()->flush();
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'lines' => $goods, 'receivedBy' => ['contactId' => $ahmed]]));
        self::assertResponseIsSuccessful();
        $invoice = $this->json();
        self::assertSame(['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], $invoice['receivedBy']);

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'lines' => $goods, 'receivedBy' => ['contactId' => $theirs->getId()->toRfc4122()]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'another customer\'s contact');
        self::assertSame('unknown_choice', $this->refusalOf('receivedBy')[0]);
        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $invoice['version'], 'lines' => [['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10']], 'receivedBy' => ['contactId' => $ahmed]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an invoice handing no goods over names nobody');
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path().'/preview', $this->invoice(['lines' => $goods, 'receivedBy' => ['name' => ['Sami']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a name is a text');

        $this->changeReceiverRule($customer, 'required');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful('named on the draft, issued');
        $this->postJson($this->path(), $this->invoice(['lines' => $goods]));
        $nobody = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($nobody).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('receiver_required', $this->refusalOf('receivedBy')[0]);
        $this->getJson($this->path($nobody));
        $draft = $this->json();
        self::assertSame(['draft', null, 'required'], [$draft['status'], $draft['number'], $draft['receiverRule']]);
        $addSami = $this->invoice(['version' => $draft['version'], 'lines' => $goods, 'receivedBy' => ['name' => ' Sami Trabelsi ', 'addToContacts' => true]]);
        $this->sendJson('PUT', $this->path($nobody), $addSami);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'adding to the contacts writes the customer, which this clerk may not');
        self::assertSame('contacts_not_writable', $this->refusalOf('receivedBy')[0]);
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM contact WHERE customer_id = ?', [$this->customerId]), 'nobody added');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('counter@twes.local', 'password-1234', $company, ['invoice.read', 'invoice.write', 'invoice.issue', 'customer.write'], 'counter');
        $this->login('counter@twes.local', 'password-1234');
        $this->sendJson('PUT', $this->path($nobody), $addSami);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($nobody).'/issue', null);
        self::assertResponseIsSuccessful();
        $issued = $this->json();
        self::assertSame(['Sami Trabelsi', 'required'], [$this->receivedName($issued), $issued['receiverRule']]);
        $linked = $issued['receivedBy'] ?? null;
        self::assertIsArray($linked);
        self::assertIsString($linked['contactId'] ?? null, 'the name added to the contacts is linked to it');
        self::assertNotNull($issued['number']);
        self::assertSame([['first_name' => 'Ahmed', 'last_name' => 'Ben Salem'], ['first_name' => 'Sami', 'last_name' => 'Trabelsi']], $this->em()->getConnection()->fetchAllAssociative('SELECT first_name, last_name FROM contact WHERE customer_id = ? ORDER BY last_name', [$this->customerId]));

        $this->client->request('GET', $this->path($nobody).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<bdi>Sami Trabelsi</bdi>', (string) $this->client->getResponse()->getContent(), 'the stored PDF says who received');
        // The version as it stands: the worker's storing of the PDF counted a save after the issue answered.
        $this->getJson($this->path($nobody));
        $this->sendJson('PUT', $this->path($nobody), $this->invoice(['version' => $this->json()['version'] ?? null, 'lines' => $goods, 'receivedBy' => ['name' => 'Sami Trabelsy']]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an issued invoice is never changed');
        self::assertSame(['invoice_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->getJson($this->path($nobody));
        self::assertSame('Sami Trabelsi', $this->receivedName($this->json()));

        $journal = $this->em()->getConnection()->fetchFirstColumn("SELECT changes::text FROM audit_log WHERE entity_type = 'invoice'");
        self::assertContains('{"fields": ["receivedBy"]}', $journal, 'the journal keeps the field');
        self::assertSame([], array_values(array_filter($journal, static fn (mixed $changes): bool => \is_string($changes) && (str_contains($changes, 'Sami') || str_contains($changes, 'Ahmed')))), 'and never the name');

        $this->changeReceiverRule($customer, 'off');
        $this->postJson($this->path(), $this->invoice(['lines' => $goods, 'receivedBy' => ['name' => 'Sami', 'addToContacts' => true]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
        self::assertEquals(2, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM contact WHERE customer_id = ?', [$this->customerId]), 'nobody added by a refusal');
    }

    public function testNamingWhoReceivedAsksTheInvoicesOwnRightsInItsOwnCompany(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $their = $this->customer('CLI-0009', 'standard', company: $globex);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $globex->getId()) ?? throw new \LogicException('no unit');
        $theirInvoice = static::getContainer()->get(ManageInvoices::class)->create($globex, new InvoiceInput($their->getId(), null, new InvoiceHeader(), [new InvoiceLineInput(null, 'Pose', '1', $unit->getId(), '10')]), null)->getId()->toRfc4122();

        $this->signedIn(['invoice.read']);
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']], 'receivedBy' => ['name' => 'Sami']]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'naming who received is writing the invoice: invoice.write');
        $this->getJson($this->companyPath().'/invoice-options/customers/'.$their->getId()->toRfc4122().'/receivers');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the contacts are offered with invoice.write, which names them');
        $this->sendJson('PUT', $this->path($theirInvoice), $this->invoice(['version' => 1, 'receivedBy' => ['name' => 'Sami']]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s invoice');
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoice-options/customers/'.$their->getId()->toRfc4122().'/receivers');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a company the person is not a member of');
    }

    public function testWhoReceivedAnIssuedInvoicesGoodsIsPutRightByTheFieldWhileItsPrintAsIssuedKeepsTheName(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $customer = $this->em()->find(Customer::class, Uuid::fromString($this->customerId)) ?? throw new \LogicException('no customer');
        $contact = Contact::create($customer, new ContactDetails('Ahmed', 'Ben Salah', null, null, null), false, self::heldNow());
        $this->em()->persist($contact);
        self::inATransaction(fn () => $this->em()->flush());
        $ahmed = $contact->getId()->toRfc4122();
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']], 'receivedBy' => ['name' => 'Mauvais 4821']]));
        $id = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft names its receiver as it is revised');
        self::assertSame(['invoice_receiver_as_drafted', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->path($id).'/pdf');
        $sha = $this->em()->getConnection()->fetchOne('SELECT f.sha256 FROM file f JOIN invoice i ON i.pdf_file_id = f.id WHERE i.id = ?', [$id]);
        self::assertIsString($sha);

        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['contactId' => $ahmed]]);
        self::assertResponseIsSuccessful();
        $answer = $this->json();
        self::assertSame([['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], 'issued'], [$answer['receivedBy'] ?? null, $answer['status'] ?? null]);
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => $answer['receivedBy']]);
        self::assertResponseIsSuccessful('sent back as read');
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => ' Sami Trabelsi ']]);
        self::assertResponseIsSuccessful();
        self::assertSame('Sami Trabelsi', $this->receivedName($this->json()));
        $this->getJson($this->path($id));
        self::assertSame(['Sami Trabelsi', 'issued'], [$this->receivedName($this->json()), $this->json()['status'] ?? null], 'the screen says the corrected name');

        $this->client->request('GET', $this->path($id).'/pdf');
        $original = (string) $this->client->getResponse()->getContent();
        self::assertSame($sha, hash('sha256', $original), 'the original is still the file stored at issue');
        self::assertStringContainsString('<bdi>Mauvais 4821</bdi>', $original);
        $this->client->request('GET', $this->path($id).'/pdf/duplicate');
        $duplicate = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<bdi>Mauvais 4821</bdi>', $duplicate, 'a duplicate shows the invoice as issued');
        self::assertStringNotContainsString('Sami Trabelsi', $duplicate);
        $this->client->request('GET', $this->path($id).'/pdf/current');
        $current = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<bdi>Sami Trabelsi</bdi>', $current, 'an up-to-date copy says the correction');
        self::assertStringNotContainsString('Mauvais 4821', $current);

        $corrections = $this->em()->getConnection()->fetchFirstColumn("SELECT changes::text FROM audit_log WHERE action = 'invoice.receiver_corrected' AND entity_id = ?", [$id]);
        self::assertSame(['{"fields": ["receivedBy"]}', '{"fields": ["receivedBy"]}'], $corrections, 'twice changed, once sent back unchanged; the field, never the name');
        self::assertSame('["Mauvais 4821", "Ahmed Ben Salah"]', $this->em()->getConnection()->fetchOne("SELECT jsonb_path_query_array(receiver_corrections, '$[*].previous')::text FROM invoice WHERE id = ?", [$id]), 'beside the journal, every name a correction replaced is kept on the invoice');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE changes::text LIKE '%Sami%' OR changes::text LIKE '%Ahmed%' OR changes::text LIKE '%Mauvais%'"));

        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => ['Sami']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a name is a text');
        $this->changeReceiverRule($customer, 'required');
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('receiver_required', $this->refusalOf('receivedBy')[0]);
        $this->changeReceiverRule($customer, 'off');
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => 'Leila']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => null]);
        self::assertResponseIsSuccessful('switched off, the name given by mistake is taken back');
        self::assertNull($this->json()['receivedBy'] ?? null);
        $this->changeReceiverRule($customer, 'optional');

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($creditId).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a credit note hands no goods over');
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path(), $this->invoice(['lines' => [['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10']]]));
        $services = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($services).'/issue', null);
        $this->postJson($this->path($services).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'nor does an invoice of services');
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
    }

    public function testAnOriginalStoredAfterTheReceiverWasPutRightStillSaysWhoItWasIssuedNaming(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        // Kept across requests, so the renderer is down while the invoice is issued and nothing is stored then.
        $this->client->disableReboot();
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $renderer->failing = true;
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']], 'receivedBy' => ['name' => 'Mauvais 4821']]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $renderer->failing = false;
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT pdf_file_id FROM invoice WHERE id = ?', [$id]));
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => 'Sami Trabelsi']]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $this->path($id).'/pdf');
        $original = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<bdi>Mauvais 4821</bdi>', $original, 'rendered on its first download, the original prints what was issued');
        self::assertStringNotContainsString('Sami Trabelsi', $original);
    }

    public function testPuttingRightWhoReceivedAsksTheInvoicesWriteRightInItsOwnCompany(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $their = $this->customer('CLI-0009', 'standard', company: $globex);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $globex->getId()) ?? throw new \LogicException('no unit');
        $theirInvoice = static::getContainer()->get(ManageInvoices::class)->create($globex, new InvoiceInput($their->getId(), null, new InvoiceHeader(), [new InvoiceLineInput(null, 'Pose', '1', $unit->getId(), '10')]), null)->getId()->toRfc4122();
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read'], 'reader');

        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue']);
        $id = $this->issuedInvoice();
        $this->postJson($this->path($theirInvoice).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s invoice');
        $this->postJson('/api/companies/'.$globex->getId()->toRfc4122().'/invoices/'.$theirInvoice.'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a company the person is not a member of');
        $this->postJson($this->path(self::ABSENT).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson('/api/auth/logout', null);
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($this->path($id).'/receiver', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'putting right who received is writing the invoice: invoice.write');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'invoice.receiver_corrected'"));
    }

    /**
     * The name an invoice's answer says received its goods.
     *
     * @param array<array-key, mixed> $answer
     */
    private function receivedName(array $answer): mixed
    {
        $receivedBy = $answer['receivedBy'] ?? null;
        self::assertIsArray($receivedBy, 'who received is named');

        return $receivedBy['name'] ?? null;
    }

    private function changeReceiverRule(Customer $customer, string $rule): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company, customerId: $customer->getId()), InvoiceReceiverSettings::RECEIVER, SettingLevel::Customer, $rule, null);
    }

    public function testACompanyMayRefuseToIssueForACustomerDeactivatedSinceTheDraftWhileACreditNoteStillIs(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $issued = $this->issuedInvoice();
        $this->postJson($this->path($issued).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $draft = $this->stringAt($this->json(), 'id');
        $this->customerSwitchedOff($this->customerId);
        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'refused');

        $this->postJson($this->path($draft).'/issue', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['customer_deactivated', ['number' => 'CLI-0001']], $this->refusalOf('customerId'), 'the screen says which customer and why');
        self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM invoice WHERE id = ?', [$draft]), 'refused before the series');
        // A credit note corrects what was issued to the customer: it is issued whatever the company chose.
        $this->postJson($this->path($credit).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'allowed');
        $this->postJson($this->path($draft).'/issue', null);
        self::assertResponseIsSuccessful();
    }

    private function issuedInvoice(): string
    {
        $this->postJson($this->path(), $this->invoice(['lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    /** An issued invoice due the day it is issued, so the home's list of what to chase holds it. */
    private function issuedDueToday(): void
    {
        $this->postJson($this->path(), $this->invoice(['paymentTermsDays' => 0, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    /** @return list<string> the lines of the file a request just answered */
    private function exported(): array
    {
        return array_values(array_filter(explode("\n", $this->client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
    }

    /** @return list<string> */
    private function exportedFrom(string $query): array
    {
        $this->exportFile($this->companyPath().'/exports/invoices.csv'.$query);

        return $this->exported();
    }

    /**
     * A line's discount is a rate or an amount (docs/SPEC.md § 7, the live line figures, row 220): an amount is the
     * whole line's, kept with three decimals, and every way a line is copied keeps it.
     */
    public function testALineDiscountIsARateOrAnAmountAndEveryCopyKeepsIt(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Conseil', 'quantity' => '2', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '500', 'taxComponentIds' => [$this->taxId('TVA19')]];

        foreach ([['discountRate' => '10', 'discountAmount' => '5'], ['discountAmount' => '1000.001'], ['discountAmount' => '1.0005'], ['discountAmount' => '-1'], ['discountAmount' => 'dix']] as $refused) {
            $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [[...$line, ...$refused]]]));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode($refused, \JSON_THROW_ON_ERROR));
            self::assertStringContainsString('lines[0].discountAmount', (string) $this->client->getResponse()->getContent());
        }

        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [[...$line, 'discountAmount' => '150']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $lines = $this->arrayAt($this->json(), 'lines');
        self::assertSame([['150.000', null, '850.000']], \array_map(null, array_column($lines, 'discountAmount'), array_column($lines, 'discountRate'), array_column($lines, 'net')));
        self::assertSame(['850.000', '161.500', '1011.500'], [$this->json()['subtotalNet'], $this->json()['totalTax'], $this->json()['total']]);

        $this->sendJson('PUT', $this->path($id), $this->invoice(['version' => $this->storedVersion('invoice', $id), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'discountAmount' => '100']]]));
        $revised = $this->arrayAt($this->json(), 'lines');
        self::assertSame([['100.000', '900.000']], \array_map(null, array_column($revised, 'discountAmount'), array_column($revised, 'net')), 'a revision changing the amount alone changes the line');

        $this->postJson($this->path($id).'/duplicate', null);
        self::assertSame(['100.000'], array_column($this->arrayAt($this->json(), 'lines'), 'discountAmount'), 'a copy keeps it');

        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $credit = $this->json();
        self::assertSame([['100.000', '-900.000']], \array_map(null, array_column($this->arrayAt($credit, 'lines'), 'discountAmount'), array_column($this->arrayAt($credit, 'lines'), 'net')), 'a credit note gives it back with the line');
    }

    /**
     * A document discount is shared over the lines by their base, so a credit note of some of them gives back their
     * share, and the one completing the invoice takes what is left: the credit notes add up to the invoice exactly,
     * never to more. The discount is the invoice's, so a credit note takes none typed of its own.
     */
    public function testPartialCreditNotesGiveTheDocumentDiscountBackInShares(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Conseil', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => []];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'discountAmount' => '0.004', 'lines' => [$line, $line, $line]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertSame('299.996', $this->json()['amountDue']);

        // A third of 0.004 is 0.001333: the first two round it to 0.001, the third takes the 0.002 left.
        foreach ([['-0.001', '-99.999'], ['-0.001', '-99.999'], ['-0.002', '-99.998']] as [$discount, $due]) {
            $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [$line]]));
            self::assertResponseIsSuccessful();
            self::assertSame($discount, $this->json()['documentDiscount']);
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($due, $this->json()['amountDue']);
        }
        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']], 'the shares add up to the discount');

        // A sixth of 0.009 rounds up to 0.002, so four credit notes take 0.008: the fifth, which does not complete the
        // invoice, takes the 0.001 left rather than its rounded share, and the credit notes never give back more.
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'discountAmount' => '0.009', 'lines' => array_fill(0, 6, $line)]));
        $sixths = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($sixths).'/issue', null);
        foreach (['-99.998', '-99.998', '-99.998', '-99.998', '-99.999', '-100.000'] as $due) {
            $this->postJson($this->path($sixths).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [$line]]));
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($due, $this->json()['amountDue']);
        }
        $this->getJson($this->path($sixths));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']], 'never more than the discount');

        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line]]));
        $other = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($other).'/issue', null);
        $this->postJson($this->path($other).'/credit-notes', ['creditNoteReason' => 'Geste']);
        $this->sendJson('PUT', $this->path($this->stringAt($this->json(), 'id')), $this->invoice(['version' => $this->storedVersion('invoice', $this->stringAt($this->json(), 'id')), 'documentTaxComponentIds' => [], 'discountAmount' => '10', 'lines' => [$line]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a credit note takes no discount of its own');
        self::assertStringContainsString('discountAmount', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A credit line names the invoice line it gives back, so a line discount given as an amount is given back in
     * proportion to the quantity credited, and the credit note completing the line takes what is left of it.
     */
    public function testAPartialCreditOfALineGivesBackItsShareOfTheLineDiscount(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Vis', 'quantity' => '10', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => [], 'discountAmount' => '50'];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line]]));
        $id = $this->stringAt($this->json(), 'id');
        $invoiceLine = array_column($this->arrayAt($this->json(), 'lines'), 'id')[0] ?? null;
        self::assertIsString($invoiceLine, 'a line answers its id');
        $this->postJson($this->path($id).'/issue', null);
        self::assertSame('950.000', $this->json()['amountDue']);

        foreach ([['3', '15.000', '-285.000'], ['7', '35.000', '-665.000']] as [$quantity, $discount, $due]) {
            $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            self::assertSame([$invoiceLine], array_column($this->arrayAt($this->json(), 'lines'), 'creditedLineId'), 'a credit line names the line it gives back');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'quantity' => $quantity, 'creditedLineId' => $invoiceLine]]]));
            self::assertResponseIsSuccessful();
            $lines = $this->arrayAt($this->json(), 'lines');
            self::assertSame([[$discount], [$invoiceLine]], [array_column($lines, 'discountAmount'), array_column($lines, 'creditedLineId')], 'the share of the discount, the link kept');
            self::assertSame([true], array_column($lines, 'givesDiscountBack'), 'a screen is told that nobody types it');
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($due, $this->json()['amountDue']);
        }
        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']]);

        // A quarter of 0.002 rounds up to 0.001: the third credit of one unit, which does not complete the line, takes
        // none rather than its rounded share, as the two before it took the whole discount.
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [[...$line, 'quantity' => '4', 'discountAmount' => '0.002']]]));
        $quartered = $this->stringAt($this->json(), 'id');
        $quarteredLine = array_column($this->arrayAt($this->json(), 'lines'), 'id')[0] ?? null;
        self::assertIsString($quarteredLine);
        $this->postJson($this->path($quartered).'/issue', null);
        foreach (['-99.999', '-99.999', '-100.000', '-100.000'] as $due) {
            $this->postJson($this->path($quartered).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'quantity' => '1', 'creditedLineId' => $quarteredLine]]]));
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($due, $this->json()['amountDue']);
        }
        $this->getJson($this->path($quartered));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']], 'never more than the discount');

        // A credit line gives back a line of the invoice it corrects, and an invoice's line gives back none.
        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $this->sendJson('PUT', $this->path($this->stringAt($this->json(), 'id')), $this->invoice(['version' => $this->storedVersion('invoice', $this->stringAt($this->json(), 'id')), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'creditedLineId' => $quarteredLine]]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('lines[0].creditedLineId', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [[...$line, 'creditedLineId' => $invoiceLine]]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('lines[0].creditedLineId', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Only a discount given as an amount is given back in shares. A line sold at a rate keeps what its credit says, so a
     * screen is told that its discount is typed, whichever way it is written.
     */
    public function testACreditOfALineSoldAtARateSaysItsDiscountIsTyped(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Vis', 'quantity' => '10', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '100', 'taxComponentIds' => [], 'discountRate' => '10'];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line]]));
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame([false], array_column($this->arrayAt($this->json(), 'lines'), 'givesDiscountBack'), 'an invoice gives nothing back');
        $this->postJson($this->path($id).'/issue', null);

        $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $creditId = $this->stringAt($this->json(), 'id');
        $credited = array_column($this->arrayAt($this->json(), 'lines'), 'creditedLineId');
        self::assertSame([false], array_column($this->arrayAt($this->json(), 'lines'), 'givesDiscountBack'));

        $byAmount = [...$line, 'quantity' => '5', 'discountRate' => null, 'discountAmount' => '40', 'creditedLineId' => $credited[0] ?? null];
        $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [$byAmount]]));
        self::assertResponseIsSuccessful();
        $lines = $this->arrayAt($this->json(), 'lines');
        self::assertSame([['40.000'], [false]], [array_column($lines, 'discountAmount'), array_column($lines, 'givesDiscountBack')], 'the amount typed is kept, and stays typed');
    }

    /**
     * A line rounded once and returned a piece at a time: three times 1.757 is a millime less than 5.272, three times
     * 4.255 one more than 12.764. The note completing the line takes what is left of it, so nothing stays due.
     */
    public function testTheCreditNotesOfALinePieceByPieceComeToWhatItCharged(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $stamp = [$this->taxId('TIMBRE')];
        foreach ([['1.850', '5', '7.274', ['-1.757', '-1.757', '-1.758']], ['4.575', '7', '16.189', ['-4.255', '-4.255', '-4.254']]] as [$price, $rate, $due, $nets]) {
            $line = ['description' => 'Vis', 'quantity' => '3', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => $price, 'discountRate' => $rate, 'taxComponentIds' => [$this->taxId('TVA19')]];
            $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => $stamp, 'lines' => [$line]]));
            $id = $this->stringAt($this->json(), 'id');
            $credited = array_column($this->arrayAt($this->json(), 'lines'), 'id')[0] ?? null;
            $this->postJson($this->path($id).'/issue', null);
            self::assertSame($due, $this->json()['amountDue']);

            foreach ($nets as $at => $net) {
                $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
                $creditId = $this->stringAt($this->json(), 'id');
                $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => $stamp, 'lines' => [[...$line, 'quantity' => '1', 'creditedLineId' => $credited]]]));
                self::assertResponseIsSuccessful();
                $this->postJson($this->path($creditId).'/issue', null);
                self::assertResponseStatusCodeSame(Response::HTTP_OK, "$price: the credit note fits what is left");
                self::assertSame($net, $this->json()['subtotalNet']);
                self::assertCount(2 === $at ? 1 : 0, $this->arrayAt($this->json(), 'fixedTaxes'), 'the completing note gives the stamp back');
            }
            $this->getJson($this->path($id));
            self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']]);
        }
    }

    /**
     * Only rounding is taken up: a piece credited at another price keeps it, however near, and a later one at the
     * invoice's own price gives none of it back.
     *
     * @param list<array{array<string, string>, string}> $pieces
     */
    #[DataProvider('piecesAtAnotherPrice')]
    public function testAPieceCreditedAtAnotherPriceKeepsIt(string $quantity, array $pieces): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Vis', 'quantity' => $quantity, 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10', 'taxComponentIds' => []];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line]]));
        $id = $this->stringAt($this->json(), 'id');
        $credited = array_column($this->arrayAt($this->json(), 'lines'), 'id')[0] ?? null;
        $this->postJson($this->path($id).'/issue', null);
        foreach ($pieces as [$changed, $net]) {
            $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'quantity' => '1', 'creditedLineId' => $credited, ...$changed]]]));
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseIsSuccessful();
            self::assertSame($net, $this->json()['subtotalNet']);
        }
    }

    /** @return iterable<string, array{string, list<array{array<string, string>, string}>}> */
    public static function piecesAtAnotherPrice(): iterable
    {
        yield 'far from it' => ['2', [[[], '-10.000'], [['unitPriceNet' => '9'], '-9.000']]];
        yield 'as near as rounding' => ['1', [[['unitPriceNet' => '9.998'], '-9.998']]];
        yield 'the first piece, then one at the price' => ['2', [[['unitPriceNet' => '9.999'], '-9.999'], [[], '-10.000']]];
        yield 'at a rate the invoice did not give' => ['1', [[['discountRate' => '0.01'], '-9.999']]];
    }

    /**
     * The invoice rounds its VAT once per rate and each credit note rounds its own, so the credit notes of its lines one
     * by one can come to a millime more than it charged: the note completing the invoice takes what is left of each tax.
     */
    public function testTheCreditNotesOfAnInvoiceLineByLineComeToWhatItCharged(): void
    {
        $this->signedIn(['invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit']);
        $line = ['description' => 'Vis', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '33.335', 'taxComponentIds' => [$this->taxId('TVA19')]];
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [$line, $line, $line]]));
        $id = $this->stringAt($this->json(), 'id');
        $lines = array_column($this->arrayAt($this->json(), 'lines'), 'id');
        $this->postJson($this->path($id).'/issue', null);
        // 100.005 and 19 % of it, 19.00095, rounded once.
        self::assertSame(['119.006', '19.001'], [$this->json()['amountDue'], $this->json()['totalTax']]);

        $taxes = [];
        foreach ([['-39.669', '-6.334'], ['-39.669', '-6.334'], ['-39.668', '-6.333']] as $at => [$due, $tax]) {
            $this->postJson($this->path($id).'/credit-notes', ['creditNoteReason' => 'Retour']);
            $creditId = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'creditedLineId' => $lines[$at]]]]));
            $this->postJson($this->path($creditId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_OK, 'the last credit note fits what is left');
            $taxes[] = [$this->json()['amountDue'], $this->json()['totalTax']];
        }
        self::assertSame([['-39.669', '-6.334'], ['-39.669', '-6.334'], ['-39.668', '-6.333']], $taxes);
        $this->getJson($this->path($id));
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']]);

        // Only rounding is taken up: a credit note taxing what the invoice did not tax keeps its own VAT, and is refused.
        $this->postJson($this->path(), $this->invoice(['documentTaxComponentIds' => [], 'lines' => [[...$line, 'unitPriceNet' => '50'], [...$line, 'unitPriceNet' => '50', 'taxComponentIds' => []]]]));
        $half = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($half).'/issue', null);
        self::assertSame('109.500', $this->json()['amountDue']);
        $this->postJson($this->path($half).'/credit-notes', ['creditNoteReason' => 'Retour']);
        $creditId = $this->stringAt($this->json(), 'id');
        $this->sendJson('PUT', $this->path($creditId), $this->invoice(['version' => $this->storedVersion('invoice', $creditId), 'documentTaxComponentIds' => [], 'lines' => [[...$line, 'unitPriceNet' => '100']]]));
        $this->postJson($this->path($creditId).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('109.500', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function invoice(array $changes = []): array
    {
        return [...[
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => null,
            'lines' => [],
        ], ...$changes];
    }

    /** @param list<Uuid> $defaultTaxes */
    private function customer(string $number, string $regime, array $defaultTaxes = [], ?string $defaultDiscountRate = null, ?Company $company = null): Customer
    {
        $taxRegime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', $regime);
        self::assertNotNull($taxRegime);
        $profile = self::aTunisianBusiness('Carthage Conseil', $defaultDiscountRate);
        $customer = Customer::create($company ?? $this->company, $number, $profile, null, $taxRegime, $defaultTaxes, self::heldNow());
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

    /**
     * The contacts offered to name who received are offered to whoever may name one, the invoice's write right: a reader
     * of documents learns no contact's name they could not read in the customer's file (Q23).
     */
    public function testTheReceiversAreOfferedToWhoeverMayNameOneOnly(): void
    {
        // Made before any request: a request ends the kernel the entities were made in.
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $their = $this->customer('CLI-0009', 'standard', company: $globex);
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['invoice.read', 'invoice.write'], 'writer');
        $this->signedIn(['invoice.read']);

        $this->getJson($this->companyPath().'/invoice-options/customers/'.$this->customerId.'/receivers');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a reader of invoices is refused as for any right missing');

        $this->login('writer@twes.local', 'password-1234');
        $this->getJson($this->companyPath().'/invoice-options/customers/'.$this->customerId.'/receivers');
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/invoice-options/customers/'.$their->getId()->toRfc4122().'/receivers');
        self::assertSame([], $this->jsonList(), 'another company\'s customer offers no contact');
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    /** The most one selection an action takes may hold, as the operator set it. */
    private function selectionMost(): int
    {
        return static::getContainer()->getParameter('app.list_limits')[ListLimits::SELECTION];
    }

    private function path(?string $id = null): string
    {
        return $this->companyPath().'/invoices'.(null === $id ? '' : '/'.$id);
    }

    private function give(string $key, int|bool|string $value): void
    {
        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company')), $key, SettingLevel::Company, $value, null);
    }
}
