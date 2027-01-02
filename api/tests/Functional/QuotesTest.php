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
use App\Module\Customers\Domain\Model\Contact;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\ContactDetails;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakePdfRenderer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/** Quotes through the API: drafted, sent, answered, printed and invoiced. */
final class QuotesTest extends ApiTestCase
{
    private const string ABSENT = '0192c3a4-0000-7000-8000-000000000000';
    private const array WRITER = ['quote.read', 'quote.write', 'invoice.read', 'invoice.write'];

    private Company $company;
    private Customer $customer;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customer = $this->customer('CLI-0001');
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Tour CNC', null, ProductKind::Goods, '1250'), $this->unit('C62'), null, [$this->tax('FODEC')->getId(), $this->tax('TVA19')->getId()], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    /**
     * The question before sending names the number the draft will carry, as an invoice's does before issuing, and
     * asking takes nothing from the series; a sent quote has none left to be told, and another company's is no one's.
     */
    public function testADraftIsToldTheNumberSendingWillGiveItAndAskingTakesNone(): void
    {
        $this->signedIn(self::WRITER);
        $first = $this->draft();
        $second = $this->draft();

        $this->getJson($this->path($first).'/next-number');
        self::assertResponseIsSuccessful();
        $told = $this->stringAt($this->json(), 'number');
        $this->getJson($this->path($second).'/next-number');
        self::assertSame($told, $this->stringAt($this->json(), 'number'), 'asking took nothing from the series');
        $this->postJson($this->path($first).'/send', null);
        self::assertResponseIsSuccessful();
        self::assertSame($told, $this->stringAt($this->json(), 'number'), 'the number said is the number given');

        $this->getJson($this->path($first).'/next-number');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['quote_sent_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->getJson($this->path($second).'/next-number');
        self::assertNotSame($told, $this->stringAt($this->json(), 'number'), 'the next draft is told the next number');
        $this->getJson('/api/companies/'.$this->createCompany('Elsewhere')->getId()->toRfc4122().'/quotes/'.$second.'/next-number');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAWriterDraftsAQuoteFiguredAsTheInvoiceWillBeWithoutItsStamp(): void
    {
        $this->signedIn(self::WRITER);

        $this->postJson($this->path(), $this->quote());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $quote = $this->json();
        self::assertSame(['draft', null, null, null, false], [$quote['status'], $quote['number'], $quote['issueDate'], $quote['validUntil'], $quote['expired']]);
        self::assertSame(['Tour CNC', 'Pose'], array_column($this->arrayAt($quote, 'lines'), 'description'));
        self::assertSame(['1250.0000', '40.0000'], array_column($this->arrayAt($quote, 'lines'), 'unitPriceNet'), 'the product\'s price, a list price absent');
        self::assertSame(['10.000', null], array_column($this->arrayAt($quote, 'lines'), 'discountRate'));
        self::assertSame(['2250.000', '60.000'], array_column($this->arrayAt($quote, 'lines'), 'net'));
        // FODEC 1 % of 2250 enters the VAT base of its line: VAT 19 % of (2272.5 + 60). No stamp: that is the invoice's.
        $taxes = $this->arrayAt($quote, 'taxes');
        self::assertSame([['FODEC', '22.500'], ['TVA19', '443.175']], \array_map(null, array_column($taxes, 'code'), array_column($taxes, 'amount')));
        self::assertSame(['2310.000', '0.000', '465.675', '2775.675'], [$quote['subtotalNet'], $quote['documentDiscount'], $quote['totalTax'], $quote['total']]);
        self::assertSame('[]', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'quote.created'"));

        $this->postJson($this->path(), $this->quote(['discountAmount' => '10']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['10.000', '10.000'], [$this->json()['discountAmount'], $this->json()['documentDiscount']]);
    }

    public function testAFreeLineThatStatesNoTaxesStartsFromTheCompanysDefaultVatAsTheInvoiceWill(): void
    {
        // One canon for the document family (C102): the quote is figured as the invoice it becomes will be.
        $this->signedIn(self::WRITER);

        $this->postJson($this->path(), $this->quote(['lines' => [
            ['description' => 'Pose', 'quantity' => '1', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '100'],
            ['description' => 'Débours', 'quantity' => '1', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '100', 'taxComponentIds' => []],
        ]]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $taxes = $this->arrayAt($this->json(), 'taxes');
        self::assertSame([['TVA19', '19.000']], \array_map(null, array_column($taxes, 'code'), array_column($taxes, 'amount')), 'the stated empty list stays untaxed');
    }

    public function testWhatTheShapeOrTheCompanyRefusesAnswersUnprocessableNamingTheField(): void
    {
        $this->signedIn(self::WRITER);
        $piece = ['description' => 'Pièce', 'quantity' => '1', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '10'];

        foreach ([
            ['customerId', ['customerId' => self::ABSENT], 'unknown_choice', []],
            ['lines[0].quantity', ['lines' => [[...$piece, 'quantity' => '1.5']]], 'quantity_decimals', ['unit' => 'C62', 'decimals' => 0]],
            ['lines[0].discountRate', ['lines' => [[...$piece, 'discountRate' => '101']]], 'invalid_rate', []],
            ['lines[0].discountAmount', ['lines' => [[...$piece, 'discountRate' => '5', 'discountAmount' => '1']]], 'discount_rate_or_amount', []],
            ['lines[0].taxComponentIds', ['lines' => [[...$piece, 'taxComponentIds' => [$this->taxId('TIMBRE')]]]], 'tax_on_document', ['tax' => 'TIMBRE']],
            ['lines[0].taxComponentIds', ['lines' => [[...$piece, 'taxComponentIds' => [$this->taxId('TVA19'), $this->taxId('TVA19')]]]], 'tax_twice', ['tax' => 'TVA19']],
            ['discountAmount', ['discountAmount' => '10.0001', 'lines' => [$piece]], 'invalid_discount', ['decimals' => 3]],
            ['discountAmount', ['discountAmount' => '11', 'lines' => [$piece]], 'discount_above_total', []],
        ] as [$field, $change, $reason, $params]) {
            $this->postJson($this->path(), $this->quote($change));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field, (string) $this->client->getResponse()->getContent());
            self::assertSame([$reason, $params], $this->refusalOf($field), $field.': the refusal names its field and why, which the screen says');
        }
        $this->getJson($this->path());
        self::assertSame([], $this->jsonList());
    }

    public function testSendingNumbersTheQuoteFromItsOwnSeriesAndBindsItsPriceForTheCustomersDays(): void
    {
        $this->signedIn(self::WRITER);
        $today = self::dayAsDate($this->company);
        $number = static fn (int $sequence): string => \sprintf('DEV-%s-%05d', $today->format('Y-m'), $sequence);

        $first = $this->draft();
        $this->postJson($this->path($first).'/send', null);
        self::assertResponseIsSuccessful();
        $quote = $this->json();
        self::assertSame(['sent', $number(1), $today->format('Y-m-d'), $today->modify('+30 days')->format('Y-m-d')], [$quote['status'], $quote['number'], $quote['issueDate'], $quote['validUntil']]);
        self::assertSame('Carthage Conseil', $this->section($quote, 'customerSnapshot')['name']);

        $this->give(SettingLevel::Customer, 'quote.validity_days', 15);
        $second = $this->draft();
        $this->postJson($this->path($second).'/send', null);
        self::assertSame([$number(2), $today->modify('+15 days')->format('Y-m-d')], [$this->json()['number'], $this->json()['validUntil']], 'the customer\'s own validity');

        $this->sendJson('PUT', $this->path($first), $this->quote(['version' => $this->storedVersion('quote', $first)]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a sent quote is fixed');
        self::assertSame(['quote_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertStringNotContainsString('record-changed', (string) $this->client->getResponse()->getContent(), 'fixed, not saved since');
        // Sent again as the screen held it before its answer was lost: the state it stands in is said, never a save since.
        $this->sendJson('PUT', $this->path($first), $this->quote(['version' => $this->storedVersion('quote', $first) - 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a resend with the version the screen held');
        self::assertSame(['quote_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'said as its state, not as a save since');
        $this->postJson($this->path($first).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'and numbered once');
        self::assertSame(['quote_sent_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        // A quote sent by mistake, or no longer pursued, is classed without follow-up as a validated note is cancelled:
        // its number stays given, and it is never refused on the customer's behalf to get it out of the way.
        $this->postJson($this->path($first).'/cancel', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['cancelled', $number(1)], [$this->json()['status'], $this->json()['number']], 'its number kept');
        $this->postJson($this->path($first).'/accept', ['answeredOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'no answer after it');
        self::assertSame(['quote_cancelled', ['reference']], $this->refusedWholeAs(), 'said by its number');
        $this->postJson($this->path($second).'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($second).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an answered quote is not classed');
        self::assertSame(['quote_not_cancellable', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM numbering_series WHERE document_type = 'quote' AND company_id = ?", [$this->company->getId()->toRfc4122()]));
    }

    /**
     * A series put back to a format it had before resumes where it stands: below the last number given in that format, it
     * would go through numbers quotes already carry, so the format is refused where it is written, not at every sending.
     */
    public function testASeriesIsNotPutBackToAFormatWhoseNumbersItWouldGiveAgain(): void
    {
        $this->signedIn([...self::WRITER, 'company.read', 'company.settings']);
        $this->writtenAs('Q-{YYYY}-{SEQ:4}', 'yearly', 1);
        self::assertResponseIsSuccessful();
        $sent = '';
        foreach (range(1, 3) as $ignored) {
            $this->postJson($this->path($this->draft()).'/send', null);
            self::assertResponseIsSuccessful();
            $sent = $this->stringAt($this->json(), 'number');
        }
        $this->writtenAs('Q-{YYYY}-{MM}-{SEQ:4}', 'monthly', 4);
        self::assertResponseIsSuccessful('no quote carries a number of that format');
        // A month began since, and one quote was sent in it.
        $this->em()->getConnection()->executeStatement("UPDATE numbering_series SET next_number = 2 WHERE document_type = 'quote' AND company_id = ?", [$this->company->getId()->toRfc4122()]);

        $this->writtenAs('Q-{YYYY}-{SEQ:4}', 'yearly', 2);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'format', 'reason' => 'format_numbers_given', 'params' => ['next' => substr($sent, 0, -1).'2', 'last' => $sent]]], $this->refusals());
        $this->writtenAs('Q{YYYY}-{SEQ:4}', 'yearly', 2);
        self::assertResponseIsSuccessful('another text gives none of them again');
        $this->postJson($this->path($this->draft()).'/send', null);
        self::assertResponseIsSuccessful();
    }

    /**
     * A send the numbering refuses says which of its two refusals it is, never that the quote changed meanwhile: a number
     * another quote already carries names that number and its series, a series gone names the establishment and the
     * document. The quote stays a draft with no number either way.
     */
    public function testASendTheNumberingRefusesSaysWhyRatherThanThatTheQuoteChanged(): void
    {
        $this->signedIn(self::WRITER);
        $company = [$this->company->getId()->toRfc4122()];
        $this->postJson($this->path($this->draft()).'/send', null);
        self::assertResponseIsSuccessful();

        // A series set back by hand gives again the number it gave last.
        $this->em()->getConnection()->executeStatement("UPDATE numbering_series SET next_number = next_number - 1 WHERE document_type = 'quote' AND company_id = ?", $company);
        $second = $this->draft();
        $this->postJson($this->path($second).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['series_number_taken', ['number', 'establishment', 'documentType']], $this->refusedWholeAs());

        $this->em()->getConnection()->executeStatement("DELETE FROM numbering_series WHERE document_type = 'quote' AND company_id = ?", $company);
        $this->postJson($this->path($second).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['no_numbering_series', ['establishment', 'documentType']], $this->refusedWholeAs());

        $this->getJson($this->path($second));
        self::assertSame(['draft', null], [$this->json()['status'], $this->json()['number']]);
    }

    /**
     * A draft saved before its customer's regime changed still carries the VAT that regime now leaves out: sent, it would
     * print the regime's mention over the VAT it charges. The send is refused as the save is, naming the line, and the
     * quote stays a draft with no number; which tax goes is the person's to say.
     */
    public function testATaxTheRegimeNowLeavesOutRefusesTheSendBeforeANumberIsTaken(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->draft();
        $export = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'export');
        $customer = $this->em()->find(Customer::class, $this->customer->getId());
        self::assertNotNull($export);
        self::assertNotNull($customer);
        $customer->revise($customer->getNumber(), $customer->getProfile(), $customer->getGroup(), $export, [], $customer->isActive(), self::heldNow());
        $this->em()->flush();

        $this->postJson($this->path($id).'/send', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('lines[0].taxComponentIds', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('The export regime does not charge TVA19.', (string) $this->client->getResponse()->getContent());
        $this->getJson($this->path($id));
        self::assertSame(['draft', null], [$this->json()['status'], $this->json()['number']]);
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->draft();
        self::assertSame(1, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->quote(['version' => 1, 'customerReference' => 'PO-78']));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->quote(['version' => 1, 'customerReference' => 'PO-79']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path($id));
        self::assertSame(['PO-78', 2], [$this->json()['customerReference'], $this->json()['version']]);
    }

    /** A document's lines are one field of it: a revision of them alone moves the version its form is checked against. */
    public function testARevisionOfItsLinesAloneMovesTheVersion(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->draft();
        $total = $this->json()['total'];
        [$sold, $fitting] = $this->arrayAt($this->quote(), 'lines');

        // The same lines in another order: every total stays, and only the lines say the quote changed.
        $this->sendJson('PUT', $this->path($id), $this->quote(['version' => 1, 'lines' => [$fitting, $sold]]));

        self::assertResponseIsSuccessful();
        self::assertSame($total, $this->json()['total']);
        self::assertSame(2, $this->json()['version']);
        $this->sendJson('PUT', $this->path($id), $this->quote(['version' => 1, 'customerReference' => 'PO-78', 'lines' => [$fitting, $sold]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->draft();

        $this->sendJson('PUT', $this->path($id), $this->quote(['version' => 1]));

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->draft();

        $this->sendJson('PUT', $this->path($id), $this->quote(['customerReference' => 'PO-78']));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    public function testTheCustomersAnswerIsRecordedAndARefusalsWordsStayOutOfTheAudit(): void
    {
        $this->signedIn(self::WRITER);
        $accepted = $this->sent();
        $refused = $this->sent();

        $this->postJson($this->path($accepted).'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame(['accepted', self::dayOf($this->company)], [$this->json()['status'], $this->json()['answeredOn']]);

        $this->postJson($this->path($refused).'/refuse', ['answeredOn' => '2000-01-01', 'refusalReason' => 'Trop cher.']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'before its issue day');
        self::assertSame('on_or_after', $this->refusalOf('answeredOn')[0]);
        $this->postJson($this->path($refused).'/refuse', ['refusalReason' => 'Trop cher.']);
        self::assertResponseIsSuccessful();
        self::assertSame(['refused', 'Trop cher.'], [$this->json()['status'], $this->json()['refusalReason']]);
        $audit = $this->text("SELECT changes::text FROM audit_log WHERE action = 'quote.refused'");
        self::assertStringContainsString('reason', $audit);
        self::assertStringNotContainsString('Trop cher', $audit);

        $this->postJson($this->path($refused).'/accept', ['answeredOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'an answered quote is answered once');
        self::assertSame(['quote_answered_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $draft = $this->draft();
        $this->postJson($this->path($draft).'/accept', ['answeredOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft is sent before it is answered');
        self::assertSame(['quote_not_sent', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($draft).'/cancel', null);
        self::assertSame('cancelled', $this->json()['status']);
    }

    public function testAnAnswerIsTakenBackWhileNothingMadeFromTheQuoteStands(): void
    {
        $this->signedIn(self::WRITER);
        $refused = $this->sent();
        $this->postJson($this->path($refused).'/take-answer-back', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'there is no answer yet');
        self::assertSame(['quote_not_answered', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($refused).'/refuse', ['refusalReason' => 'Trop cher.', 'receivedBy' => ['name' => 'Sami Trabelsi']]);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path($refused).'/take-answer-back', null);
        self::assertResponseIsSuccessful();
        $quote = $this->json();
        self::assertSame(['sent', null, null, null], [$quote['status'], $quote['answeredOn'], $quote['refusalReason'], $quote['receivedBy']], 'the quote waits for its answer again');
        $audit = $this->text("SELECT changes::text FROM audit_log WHERE action = 'quote.answer_taken_back'");
        self::assertStringContainsString('refused', $audit, 'the journal says which answer went');
        self::assertStringNotContainsString('Sami', $audit);
        self::assertStringNotContainsString('Trop cher', $audit);

        $this->postJson($this->path($refused).'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('accepted', $this->json()['status'], 'and is answered as the customer did');

        $this->postJson($this->path($refused).'/deposit-invoices', ['depositPercentage' => '30', 'depositAmount' => null]);
        self::assertResponseIsSuccessful();
        [$made] = $this->arrayAt($this->json(), 'deposits');
        self::assertIsArray($made);
        $deposit = $made['invoiceId'] ?? null;
        self::assertIsString($deposit);
        $this->takenBackRefusedAs($refused, 'quote_answer_deposit');
        $this->postJson($this->companyPath().'/invoices/'.$deposit.'/cancel', null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path($refused).'/invoice', null);
        self::assertResponseIsSuccessful();
        $invoice = $this->stringAt($this->json(), 'invoiceId');
        $this->takenBackRefusedAs($refused, 'quote_answer_invoiced');
        $this->postJson($this->companyPath().'/invoices/'.$invoice.'/cancel', null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path($refused).'/take-answer-back', null);
        self::assertResponseIsSuccessful();
        self::assertSame('sent', $this->json()['status'], 'everything made from it cancelled, the answer goes');
        $this->postJson($this->path($refused).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a quote nobody accepted is not invoiced');
        $this->postJson($this->path($refused).'/cancel', null);
        self::assertSame('cancelled', $this->json()['status'], 'and may be classed without follow-up');
    }

    private function takenBackRefusedAs(string $quoteId, string $reason): void
    {
        $this->postJson($this->path($quoteId).'/take-answer-back', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([$reason, ['reference']], $this->refusedWholeAs());
        $this->getJson($this->path($quoteId));
        self::assertSame('accepted', $this->json()['status'], 'the answer stands');
    }

    public function testAnAcceptedQuoteIsInvoicedOnceIntoADraftThatTakesTheInvoicesStamp(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->sent(['customerReference' => 'RFQ-12', 'notesPrinted' => 'Livraison comprise.', 'discountAmount' => '10']);
        $this->postJson($this->path($id).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'only an accepted quote is invoiced');
        self::assertSame(['quote_invoice_not_accepted', []], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice'), 'and a refusal drafts nothing');

        $this->postJson($this->path($id).'/accept', ['answeredOn' => null]);
        $this->postJson($this->path($id).'/invoice', null);

        self::assertResponseIsSuccessful();
        $invoiceId = $this->stringAt($this->json(), 'invoiceId');
        self::assertTrue($this->json()['invoiced'], 'a quote on an invoice that stands says it is invoiced');
        $this->getJson($this->path().'?q=RFQ-12');
        self::assertSame([true], array_column($this->jsonList(), 'invoiced'), 'its list row says so too');
        $this->getJson($this->companyPath().'/invoices/'.$invoiceId);
        $invoice = $this->json();
        self::assertSame(['draft', $this->customer->getId()->toRfc4122(), 'RFQ-12', 'Livraison comprise.', '10.000'], [$invoice['status'], $invoice['customerId'], $invoice['customerReference'], $invoice['notesPrinted'], $invoice['discountAmount']]);
        self::assertSame(['Tour CNC', 'Pose'], array_column($this->arrayAt($invoice, 'lines'), 'description'));
        self::assertSame(['10.000', null], array_column($this->arrayAt($invoice, 'lines'), 'discountRate'));
        self::assertContains($this->taxId('TIMBRE'), $this->arrayAt($invoice, 'documentTaxComponentIds'), 'the invoice takes its stamp as any draft does');
        self::assertStringContainsString($id, $this->text("SELECT changes::text FROM audit_log WHERE action = 'invoice.created'"));

        $this->postJson($this->path($id).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'invoiced once');
        self::assertSame(['quote_on_invoice', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->companyPath().'/invoices/'.$invoiceId.'/cancel', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path($id));
        self::assertFalse($this->json()['invoiced'], 'its invoice cancelled, the quote is accepted again, to invoice');
        $this->getJson($this->path().'?q=RFQ-12');
        self::assertSame([false], array_column($this->jsonList(), 'invoiced'));
        $this->postJson($this->path($id).'/invoice', null);
        self::assertResponseIsSuccessful();
        self::assertNotSame($invoiceId, $this->json()['invoiceId'], 'again once that draft is cancelled');
    }

    public function testAnAcceptedQuoteIsAddedToAnOpenDraftOfItsCustomerAndInvoicedOnce(): void
    {
        $this->signedIn(self::WRITER);
        $first = $this->accepted(['customerReference' => 'RFQ-12']);
        $this->postJson($this->path($first).'/invoice', null);
        $draftId = $this->stringAt($this->json(), 'invoiceId');
        $second = $this->accepted(['customerReference' => 'RFQ-13', 'notesPrinted' => 'Pose comprise.']);

        $this->postJson($this->path($second).'/invoices/'.$draftId, null);

        self::assertResponseIsSuccessful();
        self::assertSame([$second, $draftId], [$this->json()['id'], $this->json()['invoiceId']]);
        $invoice = $this->invoiceBody($draftId);
        self::assertSame(['Tour CNC', 'Pose', 'Tour CNC', 'Pose'], array_column($this->arrayAt($invoice, 'lines'), 'description'));
        self::assertSame([$first, 'RFQ-12', null], [$invoice['quoteId'], $invoice['customerReference'], $invoice['notesPrinted']], 'the draft keeps what it says, and the quote it was drafted from');
        self::assertStringContainsString($second, $this->text("SELECT changes::text FROM audit_log WHERE action = 'invoice.revised'"));
        self::assertStringContainsString($draftId, $this->text("SELECT changes::text FROM audit_log WHERE action = 'quote.invoiced' AND entity_id = '$second'"));

        $this->postJson($this->path($second).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a quote goes on one invoice');
        self::assertSame(['quote_on_invoice', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($second).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'and is not drafted again while it stands');
        self::assertSame(['quote_on_invoice', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertCount(4, $this->arrayAt($this->invoiceBody($draftId), 'lines'));

        $this->postJson($this->companyPath().'/invoices/'.$draftId.'/cancel', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($second).'/invoice', null);
        self::assertResponseIsSuccessful('free again once that draft is cancelled');
    }

    public function testAQuoteGoesOnlyOnAnOpenDraftOfItsCustomerAndEstablishmentAndNotWithADiscountOfItsOwn(): void
    {
        $other = $this->customer('CLI-0002');
        $lyon = Establishment::create($this->company, 'LYON', 'Lyon', false, self::heldNow());
        $this->em()->persist($lyon);
        $this->em()->flush();
        $this->signedIn(self::WRITER);
        $first = $this->accepted();
        $this->postJson($this->path($first).'/invoice', null);
        $draftId = $this->stringAt($this->json(), 'invoiceId');

        $this->postJson($this->path($this->sent()).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'only an accepted quote is invoiced');
        self::assertSame(['quote_invoice_not_accepted', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($this->accepted()).'/invoices/'.self::ABSENT, null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Allocated over every line of the invoice, the quote's discount would move tax from one rate to another.
        $this->postJson($this->path($this->accepted(['discountAmount' => '10'])).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith('discountAmount:', $this->stringAt($this->json(), 'detail'));

        $this->postJson($this->path($this->accepted(['customerId' => $other->getId()->toRfc4122()])).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'another customer');
        self::assertStringStartsWith('invoiceId:', $this->stringAt($this->json(), 'detail'));

        $this->postJson($this->companyPath().'/invoices', [
            'customerId' => $this->customer->getId()->toRfc4122(),
            'establishmentId' => $lyon->getId()->toRfc4122(),
            'lines' => [['description' => 'Pose', 'quantity' => '1', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')]]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $lyonDraftId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($this->accepted()).'/invoices/'.$lyonDraftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a draft another establishment numbers');
        self::assertStringStartsWith('invoiceId:', $this->stringAt($this->json(), 'detail'));

        self::assertCount(2, $this->arrayAt($this->invoiceBody($draftId), 'lines'), 'no refusal added anything');
        $this->postJson($this->companyPath().'/invoices/'.$draftId.'/cancel', null);
        self::assertResponseIsSuccessful();
        $last = $this->accepted();
        $this->postJson($this->path($last).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft only, never a cancelled or an issued invoice');
        self::assertSame(['quote_target_not_draft', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->getJson($this->path($last));
        self::assertNull($this->json()['invoiceId']);
    }

    public function testInvoicingAQuoteAsksForWritingInvoicesAsWell(): void
    {
        $this->signedIn(['quote.read', 'quote.write']);
        $id = $this->sent();
        $this->postJson($this->path($id).'/accept', ['answeredOn' => null]);

        $this->postJson($this->path($id).'/invoice', null);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice'));
        $this->postJson($this->path($id).'/invoices/'.self::ABSENT, null);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'nor added to a draft');
    }

    public function testQuotingNeedsOnlyCustomersWhileInvoicingAQuoteNeedsInvoicesOn(): void
    {
        $this->signedIn([...self::WRITER, 'company.read', 'company.settings']);
        $id = $this->sent();
        $this->postJson($this->path($id).'/accept', ['answeredOn' => null]);
        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/invoices', ['enabled' => false]);
        self::assertResponseIsSuccessful('quotes do not hold invoices on');

        $this->getJson($this->path($id));
        self::assertResponseIsSuccessful('the quote is still read');
        $this->postJson($this->path($id).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nowhere to draft the invoice');
        $this->postJson($this->path($id).'/invoices/'.self::ABSENT, null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor one to add it to');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice'));

        $this->sendJson('PUT', $this->companyPath().'/modules/invoices', ['enabled' => true]);
        $this->postJson($this->path($id).'/invoice', null);
        self::assertResponseIsSuccessful();
    }

    public function testTheFormReadsItsOptionsAndPicksWithQuoteReadAloneAndNoProductsWhenTheyAreOff(): void
    {
        $this->signedIn(['quote.read', 'company.read', 'company.settings']);

        $this->getJson($this->companyPath().'/quote-options');
        self::assertResponseIsSuccessful();
        self::assertSame(['TND', 3], [$this->json()['currency'], $this->json()['currencyScale']]);
        self::assertContains('TVA19', array_column($this->arrayAt($this->json(), 'taxes'), 'code'));
        $this->getJson($this->companyPath().'/quote-options/customers?q=CLI-0001');
        self::assertSame([$this->customer->getId()->toRfc4122()], array_column($this->jsonList(), 'id'));
        $this->getJson($this->companyPath().'/quote-options/products?q=ART-001');
        self::assertSame([$this->productId], array_column($this->jsonList(), 'id'));

        $this->sendJson('PUT', $this->companyPath().'/modules/accounting_export', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/recurring', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/invoices', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/purchases', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/inventory', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/delivery_notes', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/price_lists', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/scanning', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/products', ['enabled' => false]);
        self::assertResponseIsSuccessful('nothing a quote needs holds products on');
        $this->getJson($this->companyPath().'/quote-options/products?q=ART-001');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'products off: every line is written by hand');

        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company is gone');
        $this->createUser('books@twes.local', 'password-1234', $company, ['invoice.read'], 'bookkeeper');
        $this->login('books@twes.local', 'password-1234');
        $this->getJson($this->companyPath().'/quote-options');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'reading invoices is not reading quotes');
    }

    public function testAReaderOnlyReadsAndAnotherCompanysQuoteIsNotThere(): void
    {
        $other = $this->createCompany('Globex');
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['quote.read'], 'reader');
        $this->createUser('stranger@twes.local', 'password-1234', $other, ['*'], 'owner');
        $this->signedIn(self::WRITER);
        $id = $this->draft();

        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($id));
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($id).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'sending needs quote.write');

        $this->login('stranger@twes.local', 'password-1234');
        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/quotes/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testWhoAnsweredIsNamedAtTheAnswerShownListedFoundAndPutRightAfterwards(): void
    {
        $elsewhere = $this->customer('CLI-0002');
        $this->signedIn(self::WRITER);
        $ahmed = $this->contact($this->customer->getId(), 'Ahmed', 'Ben Salah');
        $theirs = $this->contact($elsewhere->getId(), 'Someone', 'Else');

        $this->getJson($this->companyPath().'/quote-options/customers/'.$this->customer->getId()->toRfc4122().'/receivers');
        self::assertResponseIsSuccessful();
        self::assertSame([['contactId' => $ahmed, 'name' => 'Ahmed Ben Salah']], $this->jsonList(), 'the customer\'s contacts, by name only');

        $accepted = $this->sent(['customerReference' => 'RFQ-BETA']);
        $this->postJson($this->path($accepted).'/accept', ['receivedBy' => ['contactId' => $theirs]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'another customer\'s contact');
        self::assertSame('unknown_choice', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path($accepted).'/accept', ['receivedBy' => ['contactId' => $ahmed]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['accepted', ['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], 'optional'], [$this->json()['status'], $this->json()['receivedBy'], $this->json()['receiverRule']]);

        // Renamed since, the contact the quote copied stays as it was copied when the same choice is sent back.
        $this->em()->getConnection()->executeStatement("UPDATE contact SET first_name = 'Ahmad' WHERE id = ?", [$ahmed]);
        $this->postJson($this->path($accepted).'/receiver', ['receivedBy' => ['contactId' => $ahmed]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], $this->json()['receivedBy'], 'the name copied is kept');
        self::assertSame(0, $this->rows("SELECT count(*) FROM audit_log WHERE action = 'quote.receiver_corrected'"), 'sent back as read, nothing changed');

        $this->getJson($this->path().'?q=ben salah');
        self::assertSame([$accepted], array_column($this->jsonList(), 'id'), 'the list finds a quote by who answered');
        $row = $this->jsonList()[0];
        self::assertSame([['name' => 'Ahmed Ben Salah', 'contactId' => $ahmed], null], [$row['receivedBy'] ?? 'absent', \array_key_exists('receiverRule', $row) ? $row['receiverRule'] : 'absent'], 'a list row names who answered and leaves the rule to the quote\'s own answer');

        $this->give(SettingLevel::Customer, 'quote.receiver', 'required');
        $refused = $this->sent();
        $this->postJson($this->path($refused).'/refuse', ['refusalReason' => 'Trop cher.']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'nobody named where the customer\'s quotes require someone');
        self::assertSame('receiver_required', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path($refused).'/refuse', ['answeredOn' => '2000-01-01', 'receivedBy' => ['name' => 'Sami Trabelsi', 'addToContacts' => true]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an answer refused for its day');
        self::assertSame(1, $this->rows('SELECT count(*) FROM contact WHERE customer_id = \''.$this->customer->getId()->toRfc4122().'\''), 'a refused answer adds nobody to the contacts');
        $this->postJson($this->path($refused).'/refuse', ['receivedBy' => ['name' => ' Sami Trabelsi ', 'addToContacts' => true]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'adding to the contacts writes the customer, which this clerk may not');
        self::assertSame('contacts_not_writable', $this->refusalOf('receivedBy')[0]);
        self::assertSame(1, $this->rows('SELECT count(*) FROM contact WHERE customer_id = \''.$this->customer->getId()->toRfc4122().'\''), 'nobody added');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('counter@twes.local', 'password-1234', $company, [...self::WRITER, 'customer.write'], 'counter');
        $this->login('counter@twes.local', 'password-1234');
        $this->postJson($this->path($refused).'/refuse', ['receivedBy' => ['name' => ' Sami Trabelsi ', 'addToContacts' => true]]);
        self::assertResponseIsSuccessful();
        $receivedBy = $this->json()['receivedBy'];
        self::assertIsArray($receivedBy);
        self::assertSame(['refused', 'Sami Trabelsi', 'required'], [$this->json()['status'], $receivedBy['name'] ?? null, $this->json()['receiverRule']]);
        self::assertNotNull($receivedBy['contactId'] ?? null, 'the name typed became the customer\'s contact');
        $added = $this->em()->getConnection()->fetchAllAssociative('SELECT first_name, last_name FROM contact WHERE customer_id = ? ORDER BY last_name', [$this->customer->getId()->toRfc4122()]);
        self::assertSame([['first_name' => 'Ahmad', 'last_name' => 'Ben Salah'], ['first_name' => 'Sami', 'last_name' => 'Trabelsi']], $added);

        $correct = ['receivedBy' => ['name' => 'Sami Trabelsy']];
        $this->postJson($this->path($refused).'/receiver', $correct);
        self::assertResponseIsSuccessful();
        self::assertSame(['name' => 'Sami Trabelsy', 'contactId' => null], $this->json()['receivedBy']);
        $this->client->request('GET', $this->path($refused).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<div data-testid="received-by"><dt>Reçu par</dt><dd><bdi>Sami Trabelsy</bdi></dd></div>', (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered), 'the print names who answered as put right, a quote keeping no print of its own');
        self::assertSame('["Sami Trabelsi"]', $this->em()->getConnection()->fetchOne("SELECT jsonb_path_query_array(receiver_corrections, '$[*].previous')::text FROM quote WHERE id = ?", [$refused]), 'beside the journal, every name a correction replaced is kept on the quote');
        $this->postJson($this->path($refused).'/receiver', $correct);
        self::assertResponseIsSuccessful();
        $corrections = $this->em()->getConnection()->fetchFirstColumn("SELECT changes::text FROM audit_log WHERE action = 'quote.receiver_corrected'");
        self::assertCount(1, $corrections, 'the same name sent again records nothing');
        self::assertSame(['fields' => ['receivedBy']], json_decode(\is_string($corrections[0]) ? $corrections[0] : '', true), 'the journal keeps the field, never the name');
        $this->postJson($this->path($refused).'/receiver', ['receivedBy' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'nobody, where the customer\'s quotes must name someone');
        self::assertSame('receiver_required', $this->refusalOf('receivedBy')[0]);

        $draft = $this->draft();
        $this->postJson($this->path($draft).'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nobody answers a draft');
        self::assertSame(['quote_not_answered', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($this->sent()).'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a sent quote is answered first');
        self::assertSame(['quote_not_answered', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path(self::ABSENT).'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->give(SettingLevel::Customer, 'quote.receiver', 'off');
        $off = $this->sent();
        $this->postJson($this->path($off).'/accept', ['receivedBy' => ['name' => 'Sami']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('receiver_off', $this->refusalOf('receivedBy')[0]);
        $this->postJson($this->path($off).'/accept', ['receivedBy' => ['name' => ['Sami']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a name is a text');
        $this->getJson($this->path($off));
        self::assertSame(['sent', null, 'off'], [$this->json()['status'], $this->json()['receivedBy'], $this->json()['receiverRule']]);
        $this->postJson($this->path($refused).'/receiver', ['receivedBy' => null]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->json()['receivedBy'], 'switched off, someone named by mistake is taken back');
    }

    public function testAReaderSeesWhoAnsweredWithoutPuttingItRightAndAnotherCompanyReachesNeither(): void
    {
        $other = $this->createCompany('Globex');
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['quote.read'], 'reader');
        $this->createUser('stranger@twes.local', 'password-1234', $other, ['*'], 'owner');
        $this->signedIn(self::WRITER);
        $this->contact($this->customer->getId(), 'Ahmed', 'Ben Salah');
        $id = $this->sent();
        $this->postJson($this->path($id).'/accept', ['receivedBy' => ['name' => 'Sami Trabelsi']]);
        self::assertResponseIsSuccessful();
        $correct = ['receivedBy' => ['name' => 'Sami Trabelsy']];

        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($id));
        self::assertSame(['name' => 'Sami Trabelsi', 'contactId' => null], $this->json()['receivedBy']);
        $this->postJson($this->path($id).'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'putting it right needs quote.write');

        $this->login('stranger@twes.local', 'password-1234');
        $this->postJson('/api/companies/'.$other->getId()->toRfc4122().'/quotes/'.$id.'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s quote');
        $this->postJson($this->path($id).'/receiver', $correct);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a company the person is no member of');
        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/quote-options/customers/'.$this->customer->getId()->toRfc4122().'/receivers');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'another company\'s customer offers no contact');
        $this->getJson($this->companyPath().'/quote-options/customers/'.$this->customer->getId()->toRfc4122().'/receivers');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheListSortedByNumberCountsAsItsSeriesDoes(): void
    {
        $this->signedIn(['quote.read', 'quote.write']);
        $this->assertSortedByNumber('quote', $this->path(), [$this->draft(), $this->draft(), $this->draft()]);
    }

    public function testTheListSearchesNarrowsAndCountsByStatus(): void
    {
        $this->signedIn(self::WRITER);
        $sent = $this->sent(['customerReference' => 'RFQ-ALPHA']);
        $this->draft();
        $this->draft();

        $this->getJson($this->path().'?status[]=draft');
        self::assertCount(2, $this->jsonList());
        $this->getJson($this->path().'?q=alpha');
        self::assertSame([$sent], array_column($this->jsonList(), 'id'));
        $this->getJson($this->companyPath().'/quote-status-counts');
        self::assertSame(['all' => 3, 'statuses' => ['draft' => 2, 'sent' => 1, 'accepted' => 0, 'refused' => 0, 'cancelled' => 0, 'expired' => 0, 'invoiced' => 0]], $this->json());
    }

    /**
     * What the status column shows beyond the stored status is found and counted by the list too: « Expiré », a sent
     * quote past its validity on the company's day, and « Facturé », an accepted one on an invoice that still stands.
     */
    public function testTheListFindsAndCountsTheQuotesShownExpiredOrInvoiced(): void
    {
        $this->signedIn(self::WRITER);
        [$binding, $expired, $accepted, $invoiced, $lastDay] = [$this->sent(), $this->sent(), $this->accepted(), $this->accepted(), $this->sent()];
        // A quote's validity runs from the day it is sent, which a send through the API cannot backdate.
        $this->em()->getConnection()->executeStatement('UPDATE quote SET valid_until = ? WHERE id IN (?, ?)', [self::dayOf($this->company, '-1 day'), $expired, $accepted]);
        $this->em()->getConnection()->executeStatement('UPDATE quote SET valid_until = ? WHERE id = ?', [self::dayOf($this->company), $lastDay]);
        $this->postJson($this->path($invoiced).'/invoice', null);
        self::assertResponseIsSuccessful();
        $invoiceId = $this->stringAt($this->json(), 'invoiceId');

        self::assertSame([$expired], $this->found('status[]=expired'), 'the last day still binds, and an answered quote is past nothing');
        self::assertSame([$invoiced], $this->found('status[]=invoiced'));
        self::assertSame(self::sorted([$expired, $invoiced]), $this->found('status[]=expired&status[]=invoiced'));
        self::assertSame(self::sorted([$accepted, $invoiced, $expired]), $this->found('status[]=accepted&status[]=expired'));
        self::assertSame(self::sorted([$binding, $expired, $lastDay]), $this->found('status[]=sent'), 'a stored status finds what it holds, however it reads');
        self::assertSame(['draft' => 0, 'sent' => 3, 'accepted' => 2, 'refused' => 0, 'cancelled' => 0, 'expired' => 1, 'invoiced' => 1], $this->counted());

        $this->postJson($this->companyPath().'/invoices/'.$invoiceId.'/cancel', null);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->found('status[]=invoiced'), 'its invoice cancelled, the quote is to invoice again');
        self::assertSame(0, $this->counted()['invoiced']);
    }

    /** @return list<string> the ids of the quotes the list finds under this query, sorted */
    private function found(string $query): array
    {
        $this->getJson($this->path().'?'.$query);
        self::assertResponseIsSuccessful($query);

        return self::sorted(\array_map(fn (array $row): string => $this->stringAt($row, 'id'), $this->jsonList()));
    }

    /** @return array<array-key, mixed> how many quotes each status chip counts */
    private function counted(): array
    {
        $this->getJson($this->companyPath().'/quote-status-counts');
        self::assertResponseIsSuccessful();

        return $this->arrayAt($this->json(), 'statuses');
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function testASignedCopyTakenOffWaitsInTheBinUnderItsQuotesNumber(): void
    {
        $this->signedIn(['company.read', ...self::WRITER]);
        $id = $this->sent();
        $this->getJson($this->path($id));
        $number = $this->stringAt($this->json(), 'number');
        $this->uploadFile($this->path($id).'/attachments', 'signe.pdf', "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $copy = $this->stringAt($this->json(), 'id');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$copy);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson($this->companyPath().'/removed-files');
        self::assertSame(
            [['id' => $copy, 'kind' => 'quote_attachment', 'name' => 'signe.pdf', 'parentLabel' => $number, 'restorePath' => $this->path($id).'/attachments/'.$copy.'/restore']],
            \array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'kind', 'name', 'parentLabel', 'restorePath'])), $this->jsonList()),
        );
    }

    public function testAFileTakenOffADraftWaitsInTheBinWithNoNumberToNameIt(): void
    {
        $this->signedIn(['company.read', ...self::WRITER]);
        $id = $this->draft();
        $this->uploadFile($this->path($id).'/attachments', 'devis.pdf', "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $file = $this->stringAt($this->json(), 'id');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$file);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson($this->companyPath().'/removed-files');
        self::assertSame(
            [['id' => $file, 'parentId' => $id, 'parentLabel' => null]],
            \array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'parentId', 'parentLabel'])), $this->jsonList()),
            'a draft has no number yet, so the screen names it by its kind',
        );
    }

    public function testASignedCopyIsNotPutBackOnAQuoteAlreadyHoldingAsManyAsItMay(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->sent();
        $pdf = "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $this->uploadFile($this->path($id).'/attachments', 'premier.pdf', $pdf);
        $first = $this->stringAt($this->json(), 'id');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$first);
        $max = static::getContainer()->getParameter('app.files.attachments_per_subject');
        for ($i = 0; $i < $max; ++$i) {
            $this->uploadFile($this->path($id).'/attachments', \sprintf('copie-%d.pdf', $i), $pdf);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }

        $this->postJson($this->path($id).'/attachments/'.$first.'/restore', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => '', 'reason' => 'too_many_files', 'params' => ['max' => $max]]], $this->refusals(), 'said on the whole request: a restore sends no file');
    }

    public function testTheSignedCopyIsAttachedAndTheQuotePrints(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->sent();

        $this->uploadFile($this->path($id).'/attachments', 'devis-signé.pdf', '');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'an empty file');
        self::assertSame([['propertyPath' => 'file', 'reason' => 'file_empty', 'params' => []]], $this->refusals(), 'said on the file, with what to change');

        $this->uploadFile($this->path($id).'/attachments', 'devis-signé.pdf', "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $attachment = $this->stringAt($this->json(), 'id');
        $this->getJson($this->path($id));
        self::assertSame(1, $this->json()['attachmentCount']);
        $this->getJson($this->path($id).'/attachments/'.$attachment.'/content');
        self::assertResponseIsSuccessful();

        // Its tax renamed since: the quote prints the name it was sent with, in its language, with the rate it froze; a
        // company keeping the names live prints the name it has now.
        $kept = $this->text(\sprintf("SELECT q.printed_names->'taxes'->>t.code FROM quote q JOIN quote_line l ON l.quote_id = q.id JOIN quote_line_tax qt ON qt.line_id = l.id JOIN tax_component t ON t.id = qt.tax_component_id WHERE q.id = '%s' LIMIT 1", $id));
        self::assertNotSame('', $kept, 'sending kept the name of the tax it printed');
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET name = 'Autre nom', names = CAST(? AS jsonb) WHERE id IN (SELECT t.tax_component_id FROM quote_line_tax t JOIN quote_line l ON l.id = t.line_id WHERE l.quote_id = ?)", ['{"fr": "Taxe du devis"}', $id]);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $html = (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered);
        self::assertStringContainsString('Bon pour accord', $html);
        self::assertStringContainsString('jusqu’au', $html);
        self::assertStringContainsString('<p data-testid="amount-in-words">Arrêté le présent devis à la somme TTC', $html, 'a Tunisian company writes the total out in words, as on its invoices');
        self::assertStringContainsString('<bdi>'.$kept, $html);
        self::assertStringNotContainsString('Taxe du devis', $html);

        $this->give(SettingLevel::Company, 'document.names_as_issued', false);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('#<bdi>Taxe du devis \(\d+(,\d+)?\x{a0}%\)</bdi>#u', (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered));

        // Its design changed since: it prints the one it was sent in, unless the company reprints in today's look.
        $this->give(SettingLevel::Company, 'document.layout', 'compact');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('class="layout-compact"', (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered));
        $this->give(SettingLevel::Company, 'document.look_as_issued', false);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        $html = (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered);
        self::assertStringContainsString('class="layout-compact"', $html);
        self::assertStringContainsString('jusqu’au', $html, 'its content stays as sent');

        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$attachment);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'a file attached by mistake comes off');
        $this->getJson($this->path($id));
        self::assertSame(0, $this->json()['attachmentCount']);

        $this->postJson($this->path($id).'/attachments/'.$attachment.'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, '« Annuler » puts it back');
        $this->getJson($this->path($id));
        self::assertSame(1, $this->json()['attachmentCount']);
        $this->postJson($this->path($id).'/attachments/'.Uuid::v7()->toRfc4122().'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertContains('quote.attachment_restored', $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'quote'"));
    }

    /** A quote's line discounted by an amount says so, is refused as an invoice's is, and its invoice keeps it. */
    public function testALineDiscountByAnAmountIsKeptIntoTheInvoice(): void
    {
        $this->signedIn(self::WRITER);
        $pose = ['description' => 'Pose', 'quantity' => '1.5', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')]];
        $this->postJson($this->path(), $this->quote(['lines' => [[...$pose, 'discountRate' => '5', 'discountAmount' => '5']]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('lines[0].discountAmount', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->path(), $this->quote(['lines' => [[...$pose, 'discountAmount' => '60.001']]]));
        self::assertStringContainsString('lines[0].discountAmount', (string) $this->client->getResponse()->getContent());

        $id = $this->sent(['lines' => [[...$pose, 'discountAmount' => '12']]]);
        $this->getJson($this->path($id));
        self::assertSame([['12.000', null, '48.000']], \array_map(null, array_column($this->arrayAt($this->json(), 'lines'), 'discountAmount'), array_column($this->arrayAt($this->json(), 'lines'), 'discountRate'), array_column($this->arrayAt($this->json(), 'lines'), 'net')));

        $this->postJson($this->path($id).'/accept', ['answeredOn' => null]);
        $this->postJson($this->path($id).'/invoice', null);
        $this->getJson($this->companyPath().'/invoices/'.$this->stringAt($this->json(), 'invoiceId'));
        self::assertSame([['12.000', '48.000']], \array_map(null, array_column($this->arrayAt($this->json(), 'lines'), 'discountAmount'), array_column($this->arrayAt($this->json(), 'lines'), 'net')));
    }

    // docs/SPEC.md § 7, 2026-11-06 21:17: a sent quote keeps the logo it was sent with, as it keeps its design.
    public function testASentQuoteKeepsTheLogoAndWordingItWasSentWith(): void
    {
        $this->signedIn(self::WRITER);
        $this->companyLogo($this->company->getId(), self::RED_LOGO);
        $this->printedLabel($this->company->getId(), 'quote.title', 'Devis-Alpha');
        $id = $this->sent();
        $this->companyLogo($this->company->getId(), self::BLUE_LOGO);
        $this->printedLabel($this->company->getId(), 'quote.title', 'Devis-Beta');
        $printed = function (string $id): string {
            $this->client->request('GET', $this->path($id).'/pdf');
            self::assertResponseIsSuccessful();

            return (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered);
        };

        $sent = $printed($id);
        self::assertStringContainsString(self::RED_LOGO, $sent, 'the logo it was sent with');
        self::assertStringContainsString('Devis-Alpha', $sent, 'and its title as worded then');
        self::assertStringNotContainsString('Devis-Beta', $sent);
        $draft = $printed($this->draft());
        self::assertStringContainsString(self::BLUE_LOGO, $draft, 'a draft prints today\'s');
        self::assertStringContainsString('Devis-Beta', $draft);
        $this->give(SettingLevel::Company, 'document.look_as_issued', false);
        $today = $printed($id);
        self::assertStringContainsString(self::BLUE_LOGO, $today, 'in today\'s look, today\'s logo');
        self::assertStringContainsString('Devis-Beta', $today, 'and today\'s wording');
    }

    /**
     * A sent quote whose validity ends within the company's days, today included, or has ended unanswered, waits on
     * « À surveiller » for whoever may follow it up: the soonest end first, each leaving once answered, never a draft.
     */
    public function testASentQuoteNearingOrPastItsEndIsWatchedUntilAnswered(): void
    {
        $this->signedIn([...self::WRITER, 'company.read']);
        $this->give(SettingLevel::Company, 'quote.validity_days', 1);
        $tomorrow = $this->sent();
        $past = $this->sent();
        $this->em()->getConnection()->executeStatement('UPDATE quote SET valid_until = ? WHERE id = ?', [self::dayOf($this->company, '-2 days'), $past]);
        $answered = $this->accepted();
        $this->draft();
        $this->give(SettingLevel::Company, 'quote.validity_days', 2);
        $inTwoDays = $this->sent();
        $this->give(SettingLevel::Company, 'quote.validity_days', 3);
        $inThreeDays = $this->sent();

        $this->getJson($this->companyPath().'/watch');
        self::assertResponseIsSuccessful();
        self::assertContains(['quote.to_follow_up', 3], $this->watchSubjects(), 'ended two days ago, ends tomorrow, ends in two days: three days, today included');
        $rows = $this->watchRows('quote.to_follow_up');
        self::assertSame([$past, $tomorrow, $inTwoDays], array_column($rows, 'subjectId'), 'the soonest end first; never an answered quote nor a draft');
        $params = $rows[1]['params'] ?? null;
        self::assertIsArray($params);
        self::assertSame(['customer' => 'Carthage Conseil', 'validUntil' => self::dayOf($this->company, '+1 day'), 'days' => -1], array_diff_key($params, ['number' => true]));
        self::assertIsString($params['number'] ?? null);
        self::assertMatchesRegularExpression('/\S/', $params['number']);
        $ended = $rows[0]['params'] ?? null;
        self::assertIsArray($ended);
        self::assertSame(2, $ended['days'] ?? null, 'ended two days ago');
        self::assertNotContains($answered, array_column($rows, 'subjectId'));

        $this->give(SettingLevel::Company, 'watch.quotes_ending_days', 4);
        self::assertContains($inThreeDays, array_column($this->watchRows('quote.to_follow_up'), 'subjectId'), 'the company watches further ahead');
        $this->postJson($this->path($past).'/refuse', ['refusalReason' => 'Trop cher.']);
        self::assertResponseIsSuccessful();
        self::assertNotContains($past, array_column($this->watchRows('quote.to_follow_up'), 'subjectId'), 'answered: it leaves');

        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('reader@twes.local', 'password-1234', $company, ['company.read', 'quote.read'], 'reader');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->companyPath().'/watch');
        self::assertNotContains('quote.to_follow_up', array_column($this->watchSubjects(), 0), 'a reader does not follow quotes up');
    }

    /** @return list<array{mixed, mixed}> the summary's subjects as kind and count */
    private function watchSubjects(): array
    {
        $subjects = $this->json()['subjects'] ?? null;
        self::assertIsArray($subjects);

        return array_values(\array_map(static fn (mixed $subject): array => \is_array($subject) ? [$subject['kind'] ?? null, $subject['count'] ?? null] : [null, null], $subjects));
    }

    /** @return list<array<mixed>> */
    private function watchRows(string $kind): array
    {
        $this->getJson($this->companyPath().'/watch/'.$kind);
        self::assertResponseIsSuccessful();

        return array_values(array_filter($this->jsonList(), \is_array(...)));
    }

    /** @param array<string, mixed> $changes */
    private function sent(array $changes = []): string
    {
        $id = $this->draft($changes);
        $this->postJson($this->path($id).'/send', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @param array<string, mixed> $changes */
    private function accepted(array $changes = []): string
    {
        $id = $this->sent($changes);
        $this->postJson($this->path($id).'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @return array<string, mixed> */
    private function invoiceBody(string $id): array
    {
        $this->getJson($this->companyPath().'/invoices/'.$id);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    public function testACompanyMayRefuseToSendAQuoteToACustomerDeactivatedSinceItsDraft(): void
    {
        $this->signedIn(self::WRITER);
        $draft = $this->draft();
        $this->customerSwitchedOff($this->customer->getId()->toRfc4122());
        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'refused');

        $this->postJson($this->path($draft).'/send', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['customer_deactivated', ['number' => 'CLI-0001']], $this->refusalOf('customerId'));
        self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM quote WHERE id = ?', [$draft]), 'refused before the series');

        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'allowed');
        $this->postJson($this->path($draft).'/send', null);
        self::assertResponseIsSuccessful();
    }

    /**
     * « Dupliquer » on a quote, as on an invoice (one canon for the documents' copies): a new draft carrying what was
     * typed, line by line as stated, and none of what sending and the answer gave the original; checked as a save is.
     */
    public function testDuplicatingAQuoteGivesANewDraftCarryingWhatWasTypedAndNothingItEarned(): void
    {
        $this->signedIn(self::WRITER);
        $id = $this->accepted(['customerReference' => 'DA-12', 'notesPrinted' => 'Valable sous réserve de stock.', 'notesInternal' => 'Client pressé', 'discountAmount' => '5']);
        $this->getJson($this->path($id));
        $original = $this->json();
        self::assertSame('accepted', $original['status']);

        $this->postJson($this->path($id).'/duplicate', null);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $copy = $this->json();
        $copyId = $this->stringAt($copy, 'id');
        self::assertNotSame($id, $copyId);
        self::assertSame(
            ['draft', null, null, null, null, null, $original['customerId'], $original['establishmentId'], 'DA-12', 'Valable sous réserve de stock.', 'Client pressé', '5.000'],
            [$copy['status'], $copy['number'], $copy['issueDate'], $copy['validUntil'], $copy['answeredOn'], $copy['receivedBy'], $copy['customerId'], $copy['establishmentId'], $copy['customerReference'], $copy['notesPrinted'], $copy['notesInternal'], $copy['discountAmount']],
            'a copy carries what was typed, and none of what sending and the answer gave the original',
        );
        $lineOf = static fn (mixed $line): array => \is_array($line) ? [$line['productId'] ?? null, $line['description'] ?? null, $line['quantity'] ?? null, $line['unitId'] ?? null, $line['unitPriceNet'] ?? null, $line['discountRate'] ?? null, $line['taxComponentIds'] ?? null] : [];
        self::assertSame(\array_map($lineOf, $this->arrayAt($original, 'lines')), \array_map($lineOf, $this->arrayAt($copy, 'lines')), 'every line as it was stated');
        self::assertSame($original['total'], $copy['total'], 'the same lines come to the same total');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'quote.created' AND entity_id = ? AND changes->>'duplicateOfQuoteId' = ?", [$copyId, $id]), 'audited as made from the quote copied');

        $this->getJson($this->path($id));
        self::assertSame(['accepted', $original['number']], [$this->json()['status'], $this->json()['number']], 'the original is untouched by having been copied');

        $this->postJson($this->path($copyId).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a draft copies as readily: the point is the typing, not the state');

        $this->customerSwitchedOff($this->customer->getId()->toRfc4122());
        $this->postJson($this->path($id).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a customer switched off since is refused, as a save refuses it');
        self::assertSame(['customer_deactivated', ['number' => 'CLI-0001']], $this->refusalOf('customerId'));
        $this->postJson($this->path(self::ABSENT).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @param array<string, mixed> $changes */
    private function draft(array $changes = []): string
    {
        $this->postJson($this->path(), $this->quote($changes));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function quote(array $changes = []): array
    {
        return [...[
            'customerId' => $this->customer->getId()->toRfc4122(),
            'establishmentId' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'lines' => [
                ['productId' => $this->productId, 'quantity' => '2', 'discountRate' => '10'],
                ['description' => 'Pose', 'quantity' => '1.5', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')]],
            ],
        ], ...$changes];
    }

    /** A contact of the customer, as its file adds one; its id. */
    private function contact(Uuid $customerId, string $firstName, string $lastName): string
    {
        $customer = $this->em()->find(Customer::class, $customerId) ?? throw new \LogicException('no customer');
        $contact = Contact::create($customer, new ContactDetails($firstName, $lastName, null, null, null), false, self::heldNow());
        $this->em()->persist($contact);
        self::inATransaction(fn () => $this->em()->flush());

        return $contact->getId()->toRfc4122();
    }

    /** What a plain SQL count answers. */
    private function rows(string $sql): int
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsInt($value);

        return $value;
    }

    private function give(SettingLevel $level, string $key, int|bool|string $value): void
    {
        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $context = SettingLevel::Customer === $level ? new SettingContext($company, customerId: $this->customer->getId()) : new SettingContext($company);
        static::getContainer()->get(ChangeSettings::class)->change($context, $key, $level, $value, null);
    }

    private function customer(string $number): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, $regime, [], self::heldNow());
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

    /**
     * The contacts offered to name who received are offered to whoever may name one, the quote's write right: a reader
     * of documents learns no contact's name they could not read in the customer's file (Q23).
     */
    public function testTheReceiversAreOfferedToWhoeverMayNameOneOnly(): void
    {
        $this->signedIn(['quote.read']);

        $this->getJson($this->companyPath().'/quote-options/customers/'.$this->customer->getId()->toRfc4122().'/receivers');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a reader of quotes is refused as for any right missing');
    }

    private function writtenAs(string $format, string $resetPeriod, int $nextNumber): void
    {
        $series = '/api/companies/'.$this->company->getId()->toRfc4122().'/numbering-series';
        $this->getJson($series);
        $row = array_find($this->jsonList(), static fn (array $row): bool => 'quote' === $row['documentType']) ?? self::fail('no quote series');
        $this->sendJson('PUT', $series.'/'.$this->stringAt($row, 'id'), ['version' => $row['version'], 'format' => $format, 'nextNumber' => $nextNumber, 'resetPeriod' => $resetPeriod]);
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

    private function path(?string $id = null): string
    {
        return $this->companyPath().'/quotes'.(null === $id ? '' : '/'.$id);
    }

    /** One text a plain SQL read answers, such as an audit row's changes. */
    private function text(string $sql): string
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsString($value);

        return $value;
    }
}
