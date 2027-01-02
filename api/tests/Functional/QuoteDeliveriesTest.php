<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\DeliveryNotes\Infrastructure\Export\DeliveryNoteExport;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakePdfRenderer;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use DoctrineMigrations\Version20261221225500;
use DoctrineMigrations\Version20261223001500;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;

/**
 * An accepted quote is the order: it is delivered by notes on as many days as it takes, each line no more than is left of
 * it, its goods leave stock once, with the notes, and the invoices of those notes bill the price and the discount the
 * customer accepted, the parts of an amount discount summing to the whole.
 */
final class QuoteDeliveriesTest extends ApiTestCase
{
    private const string ABSENT = '0192c3a4-0000-7000-8000-000000000000';
    private const array SELLER = [
        'quote.read', 'quote.write', 'quote.remove', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate',
        'invoice.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'invoice.credit', 'stock.read', 'stock.write', 'stock.remove',
    ];

    private Company $company;
    private Customer $customer;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customer = $this->customer($this->company, 'CLI-0001');
        $now = self::heldNow();
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Tour CNC', null, ProductKind::Goods, '1250'), $this->unit('C62'), null, [$this->tax('FODEC')->getId(), $this->tax('TVA19')->getId()], $now);
        $this->em()->persist($product);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testAnAcceptedQuoteIsDeliveredInPartsAndNeverBeyondWhatIsLeft(): void
    {
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted();
        [$lathe, $pose] = $this->quoteLineIds($quoteId);

        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '2']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->json();
        self::assertSame('draft', $first['status']);
        self::assertSame([[$lathe, '2.000', '1250.0000', 'Tour CNC']], \array_map(static fn (array $line): array => [$line['sourceQuoteLineId'], $line['quantity'], $line['unitPriceNet'], $line['description']], $this->listOf($first, 'lines')));
        self::assertSame(['quoteId' => $quoteId, 'number' => $this->quoteNumber($quoteId)], $first['quote'], 'the note links to the quote it delivers');
        self::assertSame('RFQ-12', $first['customerReference'], 'for the reference the customer gave the quote');

        $this->getJson($this->path('quotes', $quoteId).'/left');
        self::assertResponseIsSuccessful();
        self::assertSame([[$lathe, '6.000', '2.000', '0.000', '4.000'], [$pose, '1.500', '0.000', '0.000', '1.500']], \array_map(static fn (array $line): array => [$line['lineId'], $line['quantity'], $line['onNotes'], $line['delivered'], $line['left']], $this->listOf($this->json(), 'lines')), 'a draft holds what it took');

        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '4.001']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['left_to_deliver', ['quantity' => '4']], $this->refusalOf("quantities[$lathe]"), 'said beside its line');
        foreach (['1e3', '1.', '.5', '+1', 'abc'] as $typed) {
            $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => $typed]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertSame(['invalid_quantity', []], $this->refusalOf("quantities[$lathe]"), $typed);
        }
        $this->postJson($this->deliver($quoteId), ['quantities' => [self::ABSENT => '1']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['unknown_choice', []], $this->refusalOf('quantities['.self::ABSENT.']'));
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '0']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['quantity_above_zero', []], $this->refusalOf("quantities[$lathe]"));
        foreach (['.5', '5.', '05', '05.5', '1e1', ' ', 'deux'] as $typed) {
            $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => $typed]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $typed);
            self::assertSame(['invalid_quantity', []], $this->refusalOf("quantities[$lathe]"), 'what is not a quantity is said beside its line: '.$typed);
        }
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '1.5']]);
        self::assertSame('quantity_decimals', $this->refusalOf("quantities[$lathe]")[0], 'a piece is whole, said beside its line too');

        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([[$lathe, '4.000'], [$pose, '1.500']], \array_map(static fn (array $line): array => [$line['sourceQuoteLineId'], $line['quantity']], $this->listOf($this->json(), 'lines')), 'with no quantities, what is left of every line');
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nothing is left');
        self::assertSame(['quote_delivered_whole', ['reference']], $this->refusedWholeAs());

        $this->getJson($this->path('quotes', $quoteId));
        $quote = $this->json();
        self::assertSame(['none', 2], [$quote['delivery'], \count($this->listOf($quote, 'deliveryNotes'))], 'drafts are listed, and deliver nothing yet');
        $this->postJson($this->path('delivery-notes', $this->stringAt($first, 'id')).'/validate', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path('quotes', $quoteId));
        self::assertSame('partly', $this->json()['delivery']);
        self::assertSame([['2.000', '6.000'], ['0.000', '1.500']], \array_map(static fn (array $line): array => [$line['delivered'], $line['onNotes']], $this->listOf($this->json(), 'lines')));
    }

    public function testARevisedNoteKeepsTheQuoteLineItDeliversAndWhatTheCustomerAccepted(): void
    {
        $sfax = Establishment::create($this->company, 'SFAX', 'Sfax', false, self::heldNow());
        $this->em()->persist($sfax);
        $this->em()->flush();
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted();
        [$lathe] = $this->quoteLineIds($quoteId);
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '6']]);
        $note = $this->json();
        $noteId = $this->stringAt($note, 'id');

        $line = $this->listOf($note, 'lines')[0];
        $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [[...$this->writableLine($line), 'quantity' => '5', 'description' => 'Tour CNC, carter gris']]]);
        self::assertResponseIsSuccessful();
        self::assertSame([[$lathe, '5.000', 'Tour CNC, carter gris']], \array_map(static fn (array $each): array => [$each['sourceQuoteLineId'], $each['quantity'], $each['description']], $this->listOf($this->json(), 'lines')), 'the line keeps its quote line through a revision');

        $note = $this->json();
        $line = $this->listOf($note, 'lines')[0];
        $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [[...$this->writableLine($line), 'quantity' => '6']]]);
        self::assertResponseIsSuccessful('its own quantity is not counted against what is left');
        $note = $this->json();
        $line = $this->listOf($note, 'lines')[0];
        // Seven of six: the lathe counts in whole pieces, so 6.001 would be refused for its decimals, not for what is left.
        foreach (['quantity' => ['7', 'left_to_deliver'], 'unitPriceNet' => ['1000', 'source_price'], 'taxComponentIds' => [[$this->taxId('TVA19')], 'source_taxes'], 'unitId' => [$this->unitId('HUR'), 'source_unit']] as $field => [$value, $reason]) {
            $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [[...$this->writableLine($line), $field => $value]]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame($reason, $this->refusalOf("lines[0].$field")[0], $field);
        }
        foreach (['quantity' => ['1e3', '1.', 'abc'], 'unitPriceNet' => ['1e3', '1250.', 'abc']] as $field => $typed) {
            foreach ($typed as $value) {
                $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [[...$this->writableLine($line), $field => $value]]]);
                self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, "$field $value");
                self::assertNotSame('', $this->refusalOf("lines[0].$field")[0], "$field $value: said on its field");
            }
        }
        foreach ([['quantity', '05', 'invalid_quantity'], ['quantity', ' 7 ', 'left_to_deliver'], ['unitPriceNet', '1e3', 'source_price']] as [$field, $value, $reason]) {
            $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [[...$this->writableLine($line), $field => $value]]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $value);
            self::assertSame($reason, $this->refusalOf("lines[0].$field")[0], $value);
        }
        $this->sendJson('PUT', $this->path('delivery-notes', $noteId), [...$this->writable($note), 'lines' => [$this->writableLine($line), $this->writableLine($line)]]);
        self::assertSame(['line_drawn_once', []], $this->refusalOf('lines[1].sourceQuoteLineId'), 'a quote line once on a note');

        $this->postJson($this->path('delivery-notes'), [...$this->writable($note), 'customerId' => $this->customer($this->company, 'CLI-0002')->getId()->toRfc4122(), 'lines' => [[...$this->writableLine($line), 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('customer_of_source', $this->refusalOf('customerId')[0], 'a quote is delivered to its customer');
        $this->postJson($this->path('delivery-notes'), [...$this->writable($note), 'establishmentId' => $sfax->getId()->toRfc4122(), 'lines' => [[...$this->writableLine($line), 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('establishment_of_source', $this->refusalOf('establishmentId')[0], 'the goods of a quote leave its establishment');
    }

    public function testWhatIsNotAnAcceptedQuoteOfTheCompanyOrNotTheCallersToDeliverIsRefused(): void
    {
        $this->signedIn(self::SELLER);
        $sent = $this->sent();
        $this->postJson($this->deliver($sent), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a quote not accepted');
        self::assertSame(['quote_not_accepted', ['reference']], $this->refusedWholeAs());
        $this->postJson($this->path('quotes'), [
            'customerId' => $this->customer->getId()->toRfc4122(),
            'establishmentId' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'lines' => [['productId' => $this->productId, 'quantity' => '1', 'discountAmount' => null]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->deliver($this->stringAt($this->json(), 'id')), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft quote is not delivered');
        self::assertSame(['quote_draft_not_accepted', []], $this->refusedWholeAs(), 'a draft has no number to be named by');
        $this->postJson($this->deliver(self::ABSENT), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('quotes', self::ABSENT).'/left');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $other = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $theirs = $this->accepted();
        $this->em()->getConnection()->executeStatement('UPDATE quote SET company_id = ? WHERE id = ?', [$other->getId()->toRfc4122(), $theirs]);
        $this->postJson($this->deliver($theirs), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s quote');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM delivery_note'), 'and a refusal drafts nothing');

        $quoteId = $this->accepted();
        $this->createUser('reader@twes.local', 'password-1234', $this->company(), ['quote.read', 'delivery_note.read'], 'reader');
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a role that may not write notes');
        $this->createUser('carrier@twes.local', 'password-1234', $this->company(), ['delivery_note.read', 'delivery_note.write'], 'carrier');
        $this->login('carrier@twes.local', 'password-1234');
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'a role that may not read quotes');
        $this->getJson($this->path('quotes', $quoteId).'/left');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'nor what is left of one');
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM delivery_note'));
    }

    public function testAQuoteWithADocumentDiscountOrADepositIsInvoicedWholeAndNotDelivered(): void
    {
        $this->signedIn([...self::SELLER, 'invoice.credit']);
        $discounted = $this->accepted(['discountAmount' => '10']);
        $this->postJson($this->deliver($discounted), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('quote_document_discount', $this->refusalOf('discountAmount')[0]);

        $deposited = $this->accepted();
        $this->postJson($this->path('quotes', $deposited).'/deposit-invoices', ['depositPercentage' => '30', 'depositAmount' => null]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->deliver($deposited), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('quote_has_deposit', $this->refusalOf('deposits')[0]);

        // Issued, then credited whole, the deposit charges nothing an invoice of the whole would have to give back.
        $depositId = $this->em()->getConnection()->fetchOne('SELECT id FROM invoice WHERE deposit');
        self::assertIsString($depositId);
        $this->postJson($this->path('invoices', $depositId).'/issue', []);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices', $depositId).'/credit-notes', ['creditNoteReason' => 'Acompte annulé']);
        self::assertResponseIsSuccessful();
        $creditId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->deliver($deposited), ['quantities' => null]);
        self::assertSame('quote_has_deposit', $this->refusalOf('deposits')[0], 'while the credit note is a draft');
        $this->postJson($this->path('invoices', $creditId).'/issue', []);
        self::assertResponseIsSuccessful();
        $this->postJson($this->deliver($deposited), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $delivered = $this->accepted();
        $this->postJson($this->deliver($delivered), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('quotes', $delivered).'/deposit-invoices', ['depositPercentage' => '30', 'depositAmount' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nor a deposit drawn once notes stand');
        self::assertSame(['quote_deposit_after_notes', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
    }

    public function testAQuoteIsInvoicedThroughItsNotesOrAsAWholeNeverBoth(): void
    {
        $this->signedIn(self::SELLER);
        $delivered = $this->accepted();
        $this->postJson($this->deliver($delivered), ['quantities' => null]);
        $noteId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('quotes', $delivered).'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a quote its notes deliver is invoiced through them');
        self::assertSame(['quote_invoiced_by_notes', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertStringContainsString('delivered by delivery notes', $this->detail());
        $this->postJson($this->path('quotes', $delivered).'/take-answer-back', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nor is the answer they rest on taken back');
        self::assertSame(['quote_answer_delivered', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        // An open draft of the same customer: another quote invoiced whole.
        $other = $this->accepted();
        $this->postJson($this->path('quotes', $other).'/invoice', null);
        self::assertResponseIsSuccessful();
        $draftId = $this->stringAt($this->json(), 'invoiceId');
        $this->postJson($this->path('quotes', $delivered).'/invoices/'.$draftId, null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nor added to an open draft');
        self::assertSame(['quote_invoiced_by_notes', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');

        $this->postJson($this->path('delivery-notes', $noteId).'/cancel', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('quotes', $delivered).'/invoice', null);
        self::assertResponseIsSuccessful('once its notes are cancelled, it is invoiced whole');

        $invoiced = $this->accepted();
        $this->postJson($this->path('quotes', $invoiced).'/invoice', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->deliver($invoiced), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a quote invoiced whole draws no note');
        self::assertSame(['quote_invoiced_whole', ['reference']], $this->refusedWholeAs());

        // Once issued, that invoice is no draft to cancel: the refusals name it, and the way out it still has.
        $issuedId = $this->em()->getConnection()->fetchOne('SELECT invoice_id FROM quote WHERE id = ?', [$invoiced]);
        self::assertIsString($issuedId);
        $this->postJson($this->path('invoices', $issuedId).'/issue', []);
        self::assertResponseIsSuccessful();
        $number = $this->stringAt($this->json(), 'number');
        $named = ['reference' => $this->quoteNumber($invoiced), 'invoice' => $number];
        $this->postJson($this->deliver($invoiced), ['quantities' => null]);
        self::assertSame(['quote_invoiced_whole_issued', $named], $this->refusalOf(''));
        foreach (['/invoice', '/invoices/'.$draftId] as $way) {
            $this->postJson($this->path('quotes', $invoiced).$way, null);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, $way);
            self::assertSame(['quote_on_issued_invoice', $named], $this->refusalOf(''), $way);
        }
    }

    /**
     * What a draft takes is checked when it is saved, and again when it is validated: a draft put back from « Récemment
     * supprimés » would otherwise deliver what another note took meanwhile, or a quote invoiced as a whole meanwhile,
     * its goods then leaving stock twice and billed twice.
     */
    public function testADraftPutBackFromTheBinIsCheckedAgainWhenValidated(): void
    {
        // « Récemment supprimés » is read in the company, as every role does.
        $this->signedIn([...self::SELLER, 'company.read']);
        $quoteId = $this->accepted();
        [$lathe] = $this->quoteLineIds($quoteId);
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '4']]);
        $binned = $this->stringAt($this->json(), 'id');
        $removal = $this->binned($binned);
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '6']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'the deleted draft holds nothing');
        $this->postJson($this->path('delivery-notes', $this->stringAt($this->json(), 'id')).'/validate', null);
        self::assertResponseIsSuccessful();
        $onHand = $this->onHand();
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path('quotes', $quoteId).'/left');
        self::assertSame(['0.000', '1.500'], array_column($this->listOf($this->json(), 'lines'), 'left'), 'ten on notes of the six accepted leave nothing, never less than nothing');
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '1']]);
        self::assertSame(['left_to_deliver', ['quantity' => '0']], $this->refusalOf("quantities[$lathe]"));

        $this->postJson($this->path('delivery-notes', $binned).'/validate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the six accepted are all on the other note');
        self::assertSame(['left_to_deliver', ['quantity' => '0']], $this->refusalOf('lines[0].quantity'));
        $this->getJson($this->path('delivery-notes', $binned));
        self::assertSame(['draft', null], [$this->json()['status'], $this->json()['number']], 'it stays a draft, and takes no number');
        self::assertSame($onHand, $this->onHand(), 'and nothing left stock');

        $whole = $this->accepted();
        $this->postJson($this->deliver($whole), ['quantities' => null]);
        $binned = $this->stringAt($this->json(), 'id');
        $removal = $this->binned($binned);
        $this->postJson($this->path('quotes', $whole).'/invoice', null);
        self::assertResponseIsSuccessful('with its only note deleted, the quote is invoiced as a whole');
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('delivery-notes', $binned).'/validate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'its goods are delivered from that invoice');
        self::assertSame('quote_invoiced_whole', $this->refusalOf('quoteId')[0]);
    }

    /**
     * A deposit draft in « Récemment supprimés » is counted by nothing that bills its quote otherwise: put back once the
     * quote was invoiced through its notes or as a whole, it is refused at issue, before the series, naming the quote.
     * Issued, it would bill money no invoice gives back.
     */
    public function testADepositPutBackFromTheBinIsRefusedAtIssueOnceItsQuoteWasBilledOtherwise(): void
    {
        $this->signedIn([...self::SELLER, 'company.read']);
        foreach (['through its notes', 'as a whole'] as $way) {
            $quoteId = $this->accepted();
            $this->postJson($this->path('quotes', $quoteId).'/deposit-invoices', ['depositPercentage' => '30', 'depositAmount' => null]);
            self::assertResponseIsSuccessful();
            $depositId = $this->stringAt($this->listOf($this->json(), 'deposits')[0], 'invoiceId');
            $this->postJson($this->path('record-removals'), ['subject' => 'invoice', 'ids' => [$depositId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $removal = $this->stringAt($this->json(), 'id');
            if ('as a whole' === $way) {
                $this->postJson($this->path('quotes', $quoteId).'/invoice', null);
                self::assertResponseIsSuccessful($way);
                $invoiceId = $this->stringAt($this->json(), 'invoiceId');
            } else {
                $this->postJson($this->deliver($quoteId), ['quantities' => null]);
                self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $way);
                $noteId = $this->stringAt($this->json(), 'id');
                $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
                self::assertResponseIsSuccessful();
                $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
                self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
                $invoiceId = $this->stringAt($this->json(), 'id');
            }
            $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
            self::assertResponseIsSuccessful($way);
            $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
            self::assertResponseIsSuccessful();

            $this->postJson($this->path('invoices', $depositId).'/issue', null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $way.': the quote is billed already, and nothing would give the deposit back');
            self::assertStringContainsString($this->quoteNumber($quoteId), $this->detail(), $way.': the refusal names the quote');
            self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM invoice WHERE id = ?', [$depositId]), $way.': refused before the series');
        }
    }

    /**
     * A printed note shows no discount: priced, it would print more than the quote it names, which the customer signs.
     * A note delivering a quote line with a discount prints no prices; one delivering lines without prints them.
     */
    public function testANoteOfADiscountedQuoteLinePrintsNoPrices(): void
    {
        $this->signedIn(self::SELLER);
        $cases = [
            'an amount off the line' => [[], false],
            'a rate off the line' => [['lines' => [['productId' => $this->productId, 'quantity' => '6', 'discountRate' => '10']]], false],
            'no discount' => [['lines' => [['productId' => $this->productId, 'quantity' => '6']]], true],
        ];
        foreach ($cases as $case => [$changes, $priced]) {
            $quoteId = $this->accepted($changes);
            $this->postJson($this->deliver($quoteId), ['quantities' => null]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $case);
            $this->client->request('GET', $this->path('delivery-notes', $this->stringAt($this->json(), 'id')).'/pdf');
            self::assertResponseIsSuccessful();
            $html = (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered);
            self::assertStringContainsString($this->quoteNumber($quoteId), $html, $case);
            if ($priced) {
                self::assertStringContainsString('250,000', $html, $case.': its prices are the quote\'s');
            } else {
                self::assertStringNotContainsString('250,000', $html, $case.': no price the quote did not accept');
            }
        }
    }

    /**
     * A note's figures on its screen, in the list, in its preview, in the export and in the credit check are what the
     * customer accepted, net of its quote line's discount: a rate as the quote's, an amount shared by quantity in the
     * notes' order, the note completing the line giving what is left of it. They stay as they were once a note is invoiced.
     */
    public function testANotesFiguresAreNetOfTheDiscountItsQuoteLineGives(): void
    {
        $this->signedIn([...self::SELLER, 'customer.read']);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '10']);
        self::assertResponseIsSuccessful();
        $quoteId = $this->accepted(['lines' => [
            ['productId' => $this->productId, 'quantity' => '3', 'discountAmount' => '10'],
            ['description' => 'Pose', 'quantity' => '3', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountRate' => '5'],
        ]]);
        [$lathe, $pose] = $this->quoteLineIds($quoteId);
        $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '1', $pose => '1']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->stringAt($this->json(), 'id');
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $second = $this->stringAt($this->json(), 'id');

        // 10 off 3 lathes: the first note's one takes 3.333, the second's two what is left, 6.667; 5 % off each Pose.
        $expected = [$first => ['1284.667', ['1246.667', '38.000']], $second => ['2569.333', ['2493.333', '76.000']]];
        $read = function () use ($first, $second): array {
            $figures = [];
            foreach ([$first, $second] as $id) {
                $this->getJson($this->path('delivery-notes', $id));
                self::assertResponseIsSuccessful();
                $note = $this->json();
                $figures[$id] = [$this->stringAt($note, 'subtotalNet'), \array_map(static fn (array $line): mixed => $line['net'], $this->listOf($note, 'lines'))];
            }

            return $figures;
        };
        self::assertSame($expected, $read(), 'each note is net of its share of the discount');

        $this->getJson($this->path('delivery-notes'));
        self::assertResponseIsSuccessful();
        $listed = [];
        foreach ($this->jsonList() as $row) {
            $listed[$this->stringAt($row, 'id')] = $this->stringAt($row, 'subtotalNet');
        }
        self::assertSame(['1284.667', '2569.333'], [$listed[$first] ?? null, $listed[$second] ?? null], 'the list reads as the note does');

        $this->getJson($this->path('delivery-notes', $second));
        $note = $this->json();
        $total = $this->stringAt($note, 'total');
        $this->postJson($this->path('delivery-notes', $second).'/preview', [...$this->writable($note), 'lines' => \array_map(fn (array $line): array => $this->writableLine($line), $this->listOf($note, 'lines'))]);
        self::assertResponseIsSuccessful();
        self::assertSame('2569.333', $this->stringAt($this->json(), 'subtotalNet'), 'a draft previewed as it stands reads as saved');

        $this->getJson($this->path('delivery-notes', $second).'/credit');
        self::assertResponseIsSuccessful();
        self::assertSame($total, $this->stringAt($this->json(), 'noteTotal'), 'the credit check counts what the note will bill');

        $rows = [];
        foreach (static::getContainer()->get(DeliveryNoteExport::class)->rows($this->company(), new ExportQuery([])) as $row) {
            $rows[] = $row[7];
        }
        sort($rows);
        self::assertSame(['1284.667', '2569.333'], $rows, 'the export writes what the note reads');

        $this->postJson($this->path('delivery-notes', $first).'/validate', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$first]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoiceId = $this->stringAt($this->json(), 'id');
        self::assertSame('1284.667', $this->stringAt($this->json(), 'subtotalNet'), 'the invoice bills what the note said');
        $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
        self::assertResponseIsSuccessful();
        self::assertSame($expected, $read(), 'invoicing a note changes no note\'s figures');
    }

    /** 1 off 3 lathes over notes of one each: what is due so far less what the notes before gave, a cancelled note giving none. */
    public function testAnAmountOffAQuoteLineIsSharedInTheNotesOrderACancelledNoteLeftOut(): void
    {
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '3', 'discountAmount' => '1']]]);
        [$lathe] = $this->quoteLineIds($quoteId);
        $notes = [];
        foreach (['cancelled', 'first', 'second'] as $name) {
            $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '1']]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $name);
            $notes[$name] = $this->stringAt($this->json(), 'id');
            if ('cancelled' === $name) {
                $this->postJson($this->path('delivery-notes', $notes[$name]).'/cancel', null);
                self::assertResponseIsSuccessful();
            }
        }

        $nets = [];
        foreach (['first', 'second'] as $name) {
            $this->getJson($this->path('delivery-notes', $notes[$name]));
            self::assertResponseIsSuccessful();
            $nets[$name] = $this->stringAt($this->json(), 'subtotalNet');
        }
        self::assertSame(['first' => '1249.667', 'second' => '1249.666'], $nets, '0.333 is due after one, 0.667 after two');

        $this->getJson($this->path('delivery-notes', $notes['cancelled']));
        self::assertSame('1249.667', $this->stringAt($this->json(), 'subtotalNet'), 'a cancelled note reads its own share, giving none to the others');

        // A revision writes the first draft's lines anew: it keeps its place, and so do the second's figures.
        $this->getJson($this->path('delivery-notes', $notes['first']));
        $first = $this->json();
        $changed = [...$this->writable($first), 'lines' => [[...$this->writableLine($this->listOf($first, 'lines')[0]), 'description' => 'Tour CNC, carter gris']]];
        $this->postJson($this->path('delivery-notes', $notes['first']).'/preview', $changed);
        self::assertResponseIsSuccessful();
        self::assertSame('1249.667', $this->stringAt($this->json(), 'subtotalNet'), 'previewed with its lines changed, the draft keeps its place');
        $this->sendJson('PUT', $this->path('delivery-notes', $notes['first']), $changed);
        self::assertResponseIsSuccessful();
        self::assertSame('1249.667', $this->stringAt($this->json(), 'subtotalNet'));
        $this->getJson($this->path('delivery-notes', $notes['second']));
        self::assertSame('1249.666', $this->stringAt($this->json(), 'subtotalNet'), 'revising another note moves nothing');

        // Invoiced in their order, each note's invoice comes to what the note reads. Out of their order an invoice shares
        // by the invoices before it, and the two differ by a millime (plan row 293).
        foreach (['first' => '1249.667', 'second' => '1249.666'] as $name => $net) {
            $this->postJson($this->path('delivery-notes', $notes[$name]).'/validate', null);
            self::assertResponseIsSuccessful();
            $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$notes[$name]]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            self::assertSame($net, $this->stringAt($this->json(), 'subtotalNet'), $name.' invoiced');
        }
    }

    /** A cancelled note keeps the share it had, though no other note stands for its quote line: 30 off its six lathes. */
    public function testACancelledNoteKeepsItsShareOfTheDiscountWhateverStandsBesideIt(): void
    {
        $this->signedIn(self::SELLER);
        foreach ([true, false] as $numbered) {
            $case = $numbered ? 'cancelled once numbered' : 'cancelled as a draft';
            $quoteId = $this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '6', 'discountAmount' => '30']]]);
            $noteId = $this->delivered($quoteId, null, $numbered);
            $this->postJson($this->path('delivery-notes', $noteId).'/cancel', null);
            self::assertResponseIsSuccessful();
            self::assertSame('7470.000', $this->stringAt($this->json(), 'subtotalNet'), $case);
            self::assertSame('7470.000', $this->netOf($noteId), $case.', read again');

            // Its goods go out on another note, which takes the whole discount: the cancelled one reads as it did.
            $again = $this->delivered($quoteId, null, true);
            self::assertSame(['7470.000', '7470.000'], [$this->netOf($again), $this->netOf($noteId)], $case.', delivered again');
        }
    }

    /**
     * 1 off three pieces at 0.3334: one piece comes to 0.333, and the share due after two would be 0.334, more than the
     * piece. A note, the list and an invoice give no more than the line comes to.
     */
    public function testAShareOfTheDiscountNeverGoesBeyondItsLine(): void
    {
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted(['lines' => [
            ['description' => 'Rondelle', 'quantity' => '3', 'unitId' => $this->unitId('C62'), 'unitPriceNet' => '0.3334', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountAmount' => '1'],
        ]]);
        [$washer] = $this->quoteLineIds($quoteId);
        foreach (['first', 'second', 'third'] as $name) {
            $noteId = $this->delivered($quoteId, [$washer => '1'], true);
            self::assertSame('0.000', $this->netOf($noteId), $name);
            $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $name.' invoiced');
            self::assertSame('0.000', $this->stringAt($this->json(), 'subtotalNet'), $name.' invoiced');
        }
        $this->getJson($this->path('delivery-notes'));
        self::assertResponseIsSuccessful();
        self::assertSame(['0.000', '0.000', '0.000'], \array_map(fn (array $row): string => $this->stringAt($row, 'subtotalNet'), $this->jsonList()));
    }

    /** What a numbered note says is what was validated: an older draft put back or revised beside it takes nothing from it. */
    public function testNoDraftMovesTheFiguresOfAValidatedNote(): void
    {
        // « Récemment supprimés » is read in the company, as every role does.
        $this->signedIn([...self::SELLER, 'company.read']);
        $quoteId = $this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '6', 'discountAmount' => '30']]]);
        $removal = $this->binned($this->delivered($quoteId, null, false));
        $validated = $this->delivered($quoteId, null, true);
        self::assertSame('7470.000', $this->netOf($validated));
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame('7470.000', $this->netOf($validated), 'an older draft put back');

        // 1 off three: the draft made first gives 0.333, the validated note 0.334, the draft of two what is left, 0.666.
        $quoteId = $this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '3', 'discountAmount' => '1']]]);
        [$lathe] = $this->quoteLineIds($quoteId);
        $draft = $this->delivered($quoteId, [$lathe => '1'], false);
        $validated = $this->delivered($quoteId, [$lathe => '1'], true);
        self::assertSame(['1249.667', '1249.666'], [$this->netOf($draft), $this->netOf($validated)]);
        $this->getJson($this->path('delivery-notes', $draft));
        $note = $this->json();
        $this->sendJson('PUT', $this->path('delivery-notes', $draft), [...$this->writable($note), 'lines' => [[...$this->writableLine($this->listOf($note, 'lines')[0]), 'quantity' => '2']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['2499.334', '1249.666'], [$this->netOf($draft), $this->netOf($validated)], 'the older draft revised');
        $this->postJson($this->path('delivery-notes', $draft).'/validate', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['2499.334', '1249.666'], [$this->netOf($draft), $this->netOf($validated)], 'the older draft validated last');
    }

    /** The notes validated or cancelled before their lines kept a discount are given what they read then; a draft is left alone. */
    public function testTheNotesNumberedBeforeAreGivenTheDiscountTheyRead(): void
    {
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted(['lines' => [
            ['productId' => $this->productId, 'quantity' => '4', 'discountAmount' => '1'],
            ['description' => 'Pose', 'quantity' => '4', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountRate' => '5'],
        ]]);
        [$lathe, $pose] = $this->quoteLineIds($quoteId);
        $lone = $this->delivered($this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '6', 'discountAmount' => '30']]]), null, true);
        $this->postJson($this->path('delivery-notes', $lone).'/cancel', null);
        self::assertResponseIsSuccessful();
        $notes = [$lone];
        foreach ([true, true, false] as $validated) {
            $notes[] = $this->delivered($quoteId, [$lathe => '1', $pose => '1'], $validated);
        }
        $plain = $this->delivered($this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '2']]]), null, true);
        $kept = fn (): array => \array_map(fn (string $noteId): array => $this->em()->getConnection()->fetchAllNumeric('SELECT discount_rate::text, discount_amount::text FROM delivery_note_line WHERE delivery_note_id = ? ORDER BY position', [$noteId]), [...$notes, $plain]);
        $expected = [[[null, '30.000']], [[null, '0.250'], ['5.000', null]], [[null, '0.250'], ['5.000', null]], [[null, null], [null, null]], [[null, null]]];
        self::assertSame($expected, $kept());

        // As the release before left them: the columns there, nothing kept. Only the owner may add a column, so the
        // migration's own two are left out and the statement filling them runs alone.
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE delivery_note_line SET discount_rate = NULL, discount_amount = NULL');
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261221225500.php';
        $migration = new Version20261221225500($connection, new NullLogger());
        $migration->up(new Schema());
        $filling = array_values(array_filter($migration->getSql(), static fn (Query $query): bool => !str_starts_with($query->getStatement(), 'ALTER TABLE')));
        self::assertCount(1, $filling);
        $connection->executeStatement($filling[0]->getStatement());

        self::assertSame($expected, $kept());
    }

    /** « Brouillons et devis » erases the quotes: what a validated note says, and what its invoice bills, stay as accepted. */
    public function testANoteKeepsItsDiscountOnceItsQuoteIsErased(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company);
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $quoteId = $this->accepted(['lines' => [
            ['productId' => $this->productId, 'quantity' => '6', 'discountAmount' => '30'],
            ['description' => 'Pose', 'quantity' => '6', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountRate' => '5'],
        ]]);
        [$lathe, $pose] = $this->quoteLineIds($quoteId);
        $noteId = $this->delivered($quoteId, [$lathe => '3', $pose => '3'], true);
        self::assertSame('3849.000', $this->netOf($noteId), '15 off three lathes, 5 % off three hours');
        $this->stepUp('password-1234');
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertSame('3849.000', $this->netOf($noteId), 'the note');
        $this->client->request('GET', $this->path('delivery-notes', $noteId).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('250,000', (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered), 'discounted, it still prints no price');
        $noteLines = $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM delivery_note_line WHERE delivery_note_id = ? ORDER BY position', [$noteId]);
        self::assertIsString($noteLines[0]);
        self::assertIsString($noteLines[1]);
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId], 'quantities' => [$noteLines[0] => '1', $noteLines[1] => '1']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('1283.000', $this->stringAt($this->json(), 'subtotalNet'), 'a third of it invoiced: 5 off one lathe, 5 % off one hour');
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('2566.000', $this->stringAt($this->json(), 'subtotalNet'), 'then the rest');
    }

    /** Each note of the page delivers a quote of its own: read quote by quote, six rows would cost more than one. */
    public function testAPageOfNotesDeliveringQuotesCostsTheSameForOneRowOrSix(): void
    {
        $this->signedIn(self::SELLER);
        foreach (range(1, 6) as $n) {
            $quoteId = $this->accepted();
            [$lathe] = $this->quoteLineIds($quoteId);
            $this->delivered($quoteId, [$lathe => '1'], $n % 2 > 0);
        }
        $this->em()->clear();

        $statements = [1 => $this->statementsForAPageOf($this->path('delivery-notes'), 1), 6 => $this->statementsForAPageOf($this->path('delivery-notes'), 6)];

        self::assertSame($statements[1], $statements[6], 'six rows cost what one does');
    }

    /** The credit check counts what is left to invoice of a note, an amount off its line taken in proportion. */
    public function testTheCreditCheckTakesTheShareOfWhatIsLeftToInvoice(): void
    {
        $this->signedIn([...self::SELLER, 'customer.read']);
        $quoteId = $this->accepted(['lines' => [
            ['description' => 'Pose', 'quantity' => '3', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountAmount' => '3'],
        ]]);
        [$pose] = $this->quoteLineIds($quoteId);
        $this->postJson($this->deliver($quoteId), ['quantities' => [$pose => '2']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $noteId = $this->stringAt($this->json(), 'id');
        self::assertSame('78.000', $this->stringAt($this->json(), 'subtotalNet'), '2 hours take 2 of the 3 off');
        $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
        self::assertResponseIsSuccessful();
        $noteLine = $this->em()->getConnection()->fetchOne('SELECT id FROM delivery_note_line WHERE delivery_note_id = ?', [$noteId]);
        self::assertIsString($noteLine);
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId], 'quantities' => [$noteLine => '0.5']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('19.500', $this->stringAt($this->json(), 'subtotalNet'), 'half an hour takes half of the 1 off it');
        $this->postJson($this->path('invoices', $this->stringAt($this->json(), 'id')).'/issue', null);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path('delivery-notes', $noteId).'/credit');
        self::assertResponseIsSuccessful();
        // 1.5 hours left: 60 less three quarters of the note's 2 off, 58.500, and 19 % of it, 11.115.
        self::assertSame('69.615', $this->stringAt($this->json(), 'noteTotal'));
    }

    public function testTheGoodsLeaveOnceWithTheNotesAndTheirInvoicesBillThePriceAndTheDiscountAccepted(): void
    {
        $this->signedIn(self::SELLER);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '10']);
        self::assertResponseIsSuccessful();
        // 10 of discount over 3 pieces delivered one at a time: what is due so far less what was given, 3.333, then 6.667 - 3.333 = 3.334, then the rest, 3.333.
        $quoteId = $this->accepted(['lines' => [
            ['productId' => $this->productId, 'quantity' => '3', 'discountAmount' => '10'],
            ['description' => 'Pose', 'quantity' => '3', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountRate' => '5'],
        ]]);
        [$lathe, $pose] = $this->quoteLineIds($quoteId);

        $invoices = [];
        foreach ([1, 2, 3] as $day) {
            $this->postJson($this->deliver($quoteId), ['quantities' => [$lathe => '1', $pose => '1']]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $noteId = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
            self::assertResponseIsSuccessful();
            self::assertSame((string) (10 - $day), $this->onHand(), 'each note takes out what it delivers');
            $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $invoiceId = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
            self::assertResponseIsSuccessful();
            $invoices[] = $invoiceId;
        }

        self::assertSame('7', $this->onHand(), 'the invoices of the notes take nothing more out');
        $movements = $this->em()->getConnection()->fetchAllAssociative('SELECT source_type, quantity::text AS quantity FROM stock_movement WHERE product_id = ? AND source_type <> ? ORDER BY at', [$this->productId, 'receipt']);
        self::assertSame([['delivery_note', '-1.000'], ['delivery_note', '-1.000'], ['delivery_note', '-1.000']], \array_map(static fn (array $row): array => [$row['source_type'], $row['quantity']], $movements));

        $lines = [];
        foreach ($invoices as $invoiceId) {
            $this->getJson($this->path('invoices', $invoiceId));
            foreach ($this->listOf($this->json(), 'lines') as $line) {
                $lines[] = [$line['description'], $line['unitPriceNet'], $line['discountRate'], $line['discountAmount'], $line['net']];
            }
        }
        self::assertSame([
            ['Tour CNC', '1250.0000', null, '3.333', '1246.667'],
            ['Pose', '40.0000', '5.000', null, '38.000'],
            ['Tour CNC', '1250.0000', null, '3.334', '1246.666'],
            ['Pose', '40.0000', '5.000', null, '38.000'],
            ['Tour CNC', '1250.0000', null, '3.333', '1246.667'],
            ['Pose', '40.0000', '5.000', null, '38.000'],
        ], $lines);
        $this->getJson($this->path('quotes', $quoteId));
        $quote = $this->json();
        self::assertSame('whole', $quote['delivery']);
        self::assertSame(
            Decimal::format(Decimal::of($this->stringAt($quote, 'subtotalNet')), 3),
            Decimal::format(Decimal::sum(\array_map(static fn (array $line): \BcMath\Number => Decimal::of((string) $line[4]), $lines)), 3),
            'the three deliveries bill what the customer accepted, net of every discount',
        );
    }

    /**
     * An invoice credited whole gives its notes back to invoice, but for what came back into stock: the note reads as it
     * did before, with the share of its discount, and its goods leave once however many invoices bill them in turn.
     */
    public function testANoteIsInvoicedAgainOnceItsInvoiceIsCreditedWholeButNotWhatCameBack(): void
    {
        $this->signedIn(self::SELLER);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '10']);
        self::assertResponseIsSuccessful();
        $noteId = $this->delivered($this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '4', 'discountAmount' => '8']]]), null, true);
        $read = function () use ($noteId): array {
            $this->getJson($this->path('delivery-notes', $noteId));

            return [$this->json()['status'], $this->json()['invoicedByInvoiceId']];
        };
        $billed = function () use ($noteId): string {
            $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $this->detail());
            $invoiceId = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
            self::assertResponseIsSuccessful();

            return $invoiceId;
        };

        $first = $billed();
        self::assertSame(['invoiced', $first], $read());
        $this->credited($first, [['quantity' => '1', 'returned' => false]]);
        self::assertSame(['invoiced', $first], $read(), 'credited in part, the invoice still bills the note');
        $this->credited($first, [['quantity' => '3', 'returned' => false]]);
        self::assertSame(['validated', null], $read(), 'credited whole, it reads as before it was invoiced');
        self::assertSame('6', $this->onHand(), 'the goods stay with the customer');

        $second = $billed();
        self::assertSame(['invoiced', $second], $read());
        $this->getJson($this->path('invoices', $second));
        self::assertSame([['4.000', '8.000']], \array_map(static fn (array $line): array => [$line['quantity'], $line['discountAmount']], $this->listOf($this->json(), 'lines')), 'all of it again, its discount too');
        $this->credited($second, [['quantity' => '3', 'returned' => false], ['quantity' => '1', 'returned' => true]]);
        self::assertSame(['validated', null], $read());
        self::assertSame('7', $this->onHand(), 'one came back');
        $this->postJson($this->path('delivery-notes', $noteId).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'cancelled, it would bring back a second time what the credit note did');
        self::assertSame('note_goods_returned', $this->refusedWholeAs()[0]);

        $third = $billed();
        $this->getJson($this->path('invoices', $third));
        self::assertSame([['3.000', '6.000']], \array_map(static fn (array $line): array => [$line['quantity'], $line['discountAmount']], $this->listOf($this->json(), 'lines')), 'what the customer kept, and its share of the discount');
        self::assertSame(['invoiced', $third], $read());
        self::assertSame('7', $this->onHand(), 'no invoice of the note takes anything out');
        $this->credited($third, [['quantity' => '3', 'returned' => true, 'creditedLineId' => null]]);
        self::assertSame(['invoiced', $third], $read(), 'all of it came back, even on a line that names none: nothing is left to invoice');
        self::assertSame('10', $this->onHand());
        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_id = ? AND action LIKE 'delivery_note.invoice%' ORDER BY id", [$noteId]);
        self::assertSame(['delivery_note.invoiced', 'delivery_note.invoice_credited', 'delivery_note.invoiced', 'delivery_note.invoice_credited', 'delivery_note.invoiced'], $actions);
    }

    /**
     * Returned lines that name none of the invoice's lines come back from whatever the others left of them, in whichever
     * order the credit note says them: goods back in stock are never left to invoice a second time.
     *
     * @param list<?int> $named the line of the invoice each returned line names, in order; null for none
     */
    #[DataProvider('returnedLines')]
    public function testReturnedLinesThatNameNoneShareWhatTheOthersLeft(array $named): void
    {
        $this->signedIn(self::SELLER);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '10']);
        self::assertResponseIsSuccessful();
        $notes = \array_map(fn (): string => $this->delivered($this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '4']]]), null, true), [1, 2]);
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => $notes]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $this->detail());
        $invoiceId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path('invoices', $invoiceId));
        $sold = \array_map(fn (array $line): string => $this->stringAt($line, 'id'), $this->listOf($this->json(), 'lines'));
        self::assertCount(2, $sold);

        $this->credited($invoiceId, \array_map(static fn (?int $line): array => ['quantity' => '4', 'returned' => true, 'creditedLineId' => null === $line ? null : $sold[$line]], $named));

        self::assertSame('10', $this->onHand(), 'all of it came back');
        foreach ($notes as $noteId) {
            $this->getJson($this->path('delivery-notes', $noteId));
            self::assertSame(['invoiced', $invoiceId], [$this->json()['status'], $this->json()['invoicedByInvoiceId']], 'nothing of it is left to invoice');
        }
    }

    /** @return iterable<string, array{list<?int>}> */
    public static function returnedLines(): iterable
    {
        yield 'two naming none' => [[null, null]];
        yield 'one naming none, said before the one naming the first' => [[null, 0]];
    }

    /** Those credited whole before their credit note put their notes back: the update does, and touches no other. */
    public function testTheNotesOfInvoicesCreditedWholeBeforeAreLeftToInvoiceAgain(): void
    {
        $this->signedIn(self::SELLER);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '20']);
        $notes = [];
        foreach ([
            'credited whole' => [['quantity' => '4', 'returned' => false]],
            'some came back' => [['quantity' => '3', 'returned' => false], ['quantity' => '1', 'returned' => true]],
            'all came back' => [['quantity' => '4', 'returned' => true]],
            'credited in part' => [['quantity' => '3', 'returned' => false]],
            'not credited' => [],
        ] as $case => $credit) {
            $noteId = $this->delivered($this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '4']]]), null, true);
            if ('some came back' === $case) {
                $this->postJson($this->path('delivery-notes', $noteId).'/deliver', []);
                self::assertResponseIsSuccessful($this->detail());
            }
            $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $invoiceId = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path('invoices', $invoiceId).'/issue', null);
            self::assertResponseIsSuccessful();
            if ([] !== $credit) {
                $this->credited($invoiceId, $credit);
            }
            $notes[$case] = $noteId;
            // issue-shortcut: as the release before left it, whatever its credit note took back, which no request does any more
            $this->em()->getConnection()->executeStatement("UPDATE delivery_note SET status = 'invoiced', invoiced_by_invoice_id = ? WHERE id = ?", [$invoiceId, $noteId]);
        }
        require_once \dirname(__DIR__, 2).'/migrations/Version20261223001500.php';
        $migration = new Version20261223001500($this->em()->getConnection(), new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->em()->getConnection()->executeStatement($query->getStatement());
        }

        self::assertSame(
            ['credited whole' => ['validated', false], 'some came back' => ['delivered', false], 'all came back' => ['invoiced', true], 'credited in part' => ['invoiced', true], 'not credited' => ['invoiced', true]],
            \array_map(fn (string $noteId): array => array_values($this->em()->getConnection()->fetchAssociative('SELECT status, invoiced_by_invoice_id IS NOT NULL FROM delivery_note WHERE id = ?', [$noteId]) ?: []), $notes),
        );
    }

    public function testTheRestOfANoteLineAddedToTheDraftOfItsFirstPartKeepsTheWholeDiscountAccepted(): void
    {
        $this->signedIn(self::SELLER);
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '10']);
        self::assertResponseIsSuccessful();
        $quoteId = $this->accepted(['lines' => [['productId' => $this->productId, 'quantity' => '10', 'discountAmount' => '100']]]);
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $noteId = $this->stringAt($this->json(), 'id');
        $noteLine = $this->em()->getConnection()->fetchOne('SELECT id FROM delivery_note_line WHERE delivery_note_id = ?', [$noteId]);
        self::assertIsString($noteLine);
        $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId], 'quantities' => [$noteLine => '4']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $draftId = $this->stringAt($this->json(), 'id');
        self::assertSame('40.000', $this->listOf($this->json(), 'lines')[0]['discountAmount'], 'four of ten take four tenths of the discount');

        // The rest joins the same line of the same draft, which then bills the whole line: the whole discount with it.
        $this->postJson($this->path('invoices', $draftId).'/delivery-notes', ['deliveryNoteIds' => [$noteId]]);
        self::assertResponseIsSuccessful();
        $lines = $this->listOf($this->json(), 'lines');
        self::assertCount(1, $lines);
        self::assertSame(['10.000', '100.000', '12400.000'], [$lines[0]['quantity'], $lines[0]['discountAmount'], $lines[0]['net']]);
    }

    public function testThePrintedNoteNamesTheQuoteItDelivers(): void
    {
        $this->signedIn(self::SELLER);
        $quoteId = $this->accepted();
        $this->postJson($this->deliver($quoteId), ['quantities' => null]);
        $this->client->request('GET', $this->path('delivery-notes', $this->stringAt($this->json(), 'id')).'/pdf');
        self::assertResponseIsSuccessful();
        $html = (string) end(static::getContainer()->get(FakePdfRenderer::class)->rendered);
        self::assertStringContainsString('<dt>Devis</dt><dd><bdi>'.$this->quoteNumber($quoteId).'</bdi>', $html);
    }

    /** The company as the entity manager knows it now: the test client reboots the kernel between requests. */
    private function company(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);

        return $company;
    }

    /** Deletes the draft note into « Récemment supprimés »; the removal's id, which puts it back. */
    private function binned(string $noteId): string
    {
        $this->postJson($this->path('record-removals'), ['subject' => 'delivery_note', 'ids' => [$noteId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * A note delivering the quote, or these quantities of it by quote line id, validated when asked; its id.
     *
     * @param array<string, string>|null $quantities
     */
    private function delivered(string $quoteId, ?array $quantities, bool $validated): string
    {
        $this->postJson($this->deliver($quoteId), ['quantities' => $quantities]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $noteId = $this->stringAt($this->json(), 'id');
        if ($validated) {
            $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
            self::assertResponseIsSuccessful();
        }

        return $noteId;
    }

    /** What the note comes to before tax, read on its own. */
    private function netOf(string $noteId): string
    {
        $this->getJson($this->path('delivery-notes', $noteId));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'subtotalNet');
    }

    private function deliver(string $quoteId): string
    {
        return $this->path('quotes', $quoteId).'/delivery-notes';
    }

    /** @return list<string> */
    private function quoteLineIds(string $quoteId): array
    {
        $this->getJson($this->path('quotes', $quoteId));
        self::assertResponseIsSuccessful();

        return \array_map(fn (array $line): string => $this->stringAt($line, 'id'), $this->listOf($this->json(), 'lines'));
    }

    private function quoteNumber(string $quoteId): string
    {
        $number = $this->em()->getConnection()->fetchOne('SELECT number FROM quote WHERE id = ?', [$quoteId]);
        self::assertIsString($number);

        return $number;
    }

    /**
     * Issues a credit note of the invoice's one line, in the parts given.
     *
     * @param list<array{quantity: string, returned: bool, creditedLineId?: ?string}> $parts
     */
    private function credited(string $invoiceId, array $parts): void
    {
        $this->postJson($this->path('invoices', $invoiceId).'/credit-notes', ['creditNoteReason' => 'Erreur de facturation']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->json();
        [$line] = $this->listOf($credit, 'lines');
        $body = array_intersect_key($credit, array_flip(['version', 'customerId', 'establishmentId', 'supplyDate', 'paymentTermsDays', 'customerReference', 'notesPrinted', 'notesInternal', 'discountAmount', 'documentTaxComponentIds']));
        $this->sendJson('PUT', $this->path('invoices', $this->stringAt($credit, 'id')), [...$body, 'lines' => \array_map(static fn (array $part): array => [...array_diff_key($line, ['net' => true]), ...$part], $parts)]);
        self::assertResponseIsSuccessful($this->detail());
        $this->postJson($this->path('invoices', $this->stringAt($credit, 'id')).'/issue', null);
        self::assertResponseIsSuccessful($this->detail());
    }

    /** What is on hand of the lathe, everywhere. */
    private function onHand(): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(quantity), 0)::numeric(14, 0)::text FROM stock_movement WHERE product_id = ?', [$this->productId]);
        self::assertIsString($sum);

        return $sum;
    }

    private function detail(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function listOf(array $body, string $key): array
    {
        $list = [];
        foreach ($this->arrayAt($body, $key) as $item) {
            self::assertIsArray($item);
            $row = [];
            foreach ($item as $name => $value) {
                $row[(string) $name] = $value;
            }
            $list[] = $row;
        }

        return $list;
    }

    /**
     * What a form sends back of a note it read.
     *
     * @param array<string, mixed> $note
     *
     * @return array<string, mixed>
     */
    private function writable(array $note): array
    {
        return array_intersect_key($note, array_flip(['version', 'customerId', 'establishmentId', 'deliveryDate', 'deliveryAddressLine1', 'deliveryAddressLine2', 'deliveryPostalCode', 'deliveryCity', 'deliveryCountryCode', 'customerReference', 'remarksPrinted', 'notesInternal']));
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>
     */
    private function writableLine(array $line): array
    {
        return array_intersect_key($line, array_flip(['productId', 'description', 'quantity', 'unitId', 'unitPriceNet', 'taxComponentIds', 'lotCode', 'sourceQuoteLineId']));
    }

    /** @param array<string, mixed> $changes */
    private function sent(array $changes = []): string
    {
        $this->postJson($this->path('quotes'), [...[
            'customerId' => $this->customer->getId()->toRfc4122(),
            'establishmentId' => null,
            'customerReference' => 'RFQ-12',
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'lines' => [
                ['productId' => $this->productId, 'quantity' => '6', 'discountAmount' => '30'],
                ['description' => 'Pose', 'quantity' => '1.5', 'unitId' => $this->unitId('HUR'), 'unitPriceNet' => '40', 'taxComponentIds' => [$this->taxId('TVA19')], 'discountRate' => '10'],
            ],
        ], ...$changes]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('quotes', $id).'/send', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @param array<string, mixed> $changes */
    private function accepted(array $changes = []): string
    {
        $id = $this->sent($changes);
        $this->postJson($this->path('quotes', $id).'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function customer(Company $company, string $number): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($company);
        $customer = Customer::create($company, $number, self::aTunisianBusiness('Carthage Conseil '.$number), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function unit(string $code): Unit
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function unitId(string $code): string
    {
        return $this->unit($code)->getId()->toRfc4122();
    }

    private function tax(string $code): TaxComponent
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax;
    }

    private function taxId(string $code): string
    {
        return $this->tax($code)->getId()->toRfc4122();
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function path(string $resource, ?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource.(null === $id ? '' : '/'.$id);
    }
}
