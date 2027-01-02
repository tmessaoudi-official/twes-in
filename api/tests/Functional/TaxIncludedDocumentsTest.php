<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataHealth\Application\DataFinding;
use App\DataHealth\Application\RunDataChecks;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\TaxIncludedPresets;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether prices are typed net of tax or tax included is a company's choice where its country's preset allows it, and a
 * document's own from the day it is made: its prices are read as they were typed for good, on it and on every document
 * drawn from it. No shipped preset allows tax included, so this runs on a copy of Tunisia's that does.
 */
final class TaxIncludedDocumentsTest extends ApiTestCase
{
    private const string KEY = 'document.tax_basis';

    private Company $company;
    private string $customerId;
    private TaxIncludedPresets $included;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->included = new TaxIncludedPresets('inclusive');
    }

    protected function tearDown(): void
    {
        $this->included->remove();
        parent::tearDown();
    }

    public function testNoShippedCountryOffersIt(): void
    {
        $this->getJson($this->companyPath().'/settings?chain=parties');
        self::assertResponseIsSuccessful();
        self::assertNotContains(self::KEY, array_column($this->jsonList(), 'key'), 'one basis is no choice to show');

        $this->sendJson('PUT', $this->companyPath().'/settings/'.self::KEY, ['level' => 'company', 'value' => 'inclusive']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => self::KEY, 'reason' => 'tax_basis_not_in_preset', 'params' => []]], $this->refusals());
        self::assertSame(['exclusive', '119.000', '22.610'], $this->basisOf($this->draft('quotes')));
    }

    public function testEveryDocumentIsReadOnTheBasisItsPricesWereTypedOn(): void
    {
        $net = $this->draft('invoices');
        $this->replacePort(FiscalPresets::class, $this->included->read());

        $this->getJson($this->companyPath().'/settings?chain=parties');
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => self::KEY === $row['key']))[0] ?? null;
        self::assertSame(['inclusive', ['exclusive', 'inclusive']], [$row['value'] ?? null, $row['choices'] ?? null], 'offered where the country allows both');

        $made = [];
        foreach (['quotes', 'delivery-notes', 'invoices'] as $documents) {
            $made[$documents] = $this->draft($documents);
            self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($made[$documents]), $documents);
        }
        $this->em()->clear();
        self::assertSame(['exclusive', '119.000', '22.610'], $this->basisOf($this->read('invoices', $this->stringAt($net, 'id'))), 'one made before stays typed net');

        $this->companyChooses($this->company, self::KEY, 'exclusive');
        foreach ($made as $documents => $document) {
            $id = $this->stringAt($document, 'id');
            self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->read($documents, $id)), $documents);
            $this->sendJson('PUT', $this->companyPath().'/'.$documents.'/'.$id, ['customerReference' => 'BC 12', 'version' => $this->json()['version']] + $this->body($documents));
            self::assertResponseIsSuccessful();
            self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->json()), $documents.' revised');
            $this->postJson($this->companyPath().'/'.$documents.'/'.$id.'/preview', $this->body($documents));
            self::assertResponseIsSuccessful();
            self::assertSame('19.000', $this->json()['totalTax'], $documents.' previewed');
            $this->postJson($this->companyPath().'/'.$documents.'/'.$id.'/duplicate', null);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->json()), $documents.' copied');
            $this->postJson($this->companyPath().'/'.$documents.'/preview', $this->body($documents));
            self::assertSame('22.610', $this->json()['totalTax'], 'a new one is typed as the company chooses now');
        }
    }

    public function testWhatIsDrawnFromAQuoteTypedTaxIncludedKeepsItsBasis(): void
    {
        $this->replacePort(FiscalPresets::class, $this->included->read());
        $quote = $this->acceptedQuote();
        $another = $this->acceptedQuote();
        $this->companyChooses($this->company, self::KEY, 'exclusive');
        $netInvoice = $this->stringAt($this->draft('invoices'), 'id');
        $netNote = $this->validatedNote();

        $this->postJson($this->companyPath().'/quotes/'.$quote.'/deposit-invoices', ['depositPercentage' => '30', 'depositAmount' => null]);
        $this->assertRefused('depositPercentage', 'deposit_taxes_included');
        $this->postJson($this->companyPath().'/quotes/'.$quote.'/invoices/'.$netInvoice, null);
        $this->assertRefused('lines', 'tax_basis_differs');

        $this->postJson($this->companyPath().'/quotes/'.$quote.'/invoice', null);
        self::assertResponseIsSuccessful();
        $invoice = $this->stringAt($this->json(), 'invoiceId');
        self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->read('invoices', $invoice)));

        $this->postJson($this->companyPath().'/quotes/'.$another.'/delivery-notes', []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->json()), 'a note drawn from it');
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->companyPath().'/delivery-notes/'.$note.'/validate', null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->companyPath().'/invoices/from-delivery-notes/check', ['deliveryNoteIds' => [$note, $netNote]]);
        self::assertResponseIsSuccessful();
        self::assertSame([null, 'other_tax_basis'], array_column($this->arrayAt($this->json(), 'rows'), 'reason'), 'said before it is asked');
        $this->postJson($this->companyPath().'/invoices/from-delivery-notes', ['deliveryNoteIds' => [$note, $netNote]]);
        $this->assertRefused('deliveryNoteIds', 'notes_one_tax_basis');
        $this->postJson($this->companyPath().'/invoices/'.$netInvoice.'/delivery-notes', ['deliveryNoteIds' => [$note]]);
        $this->assertRefused('lines', 'tax_basis_differs');

        $this->postJson($this->companyPath().'/invoices/from-delivery-notes', ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['inclusive', '100.000', '19.000'], $this->basisOf($this->read('invoices', $this->stringAt($this->json(), 'id'))), 'and the invoice of the note');
    }

    /** What « one invoice for each customer » would draft is said the same by its preview and by the drafts it makes. */
    public function testNotesOfTwoBasesMakeTwoInvoicesWhereEachPartyHasItsOwn(): void
    {
        $net = $this->validatedNote();
        $this->replacePort(FiscalPresets::class, $this->included->read());
        $included = $this->validatedNote();
        $this->companyChooses($this->company, 'delivery_note.mixed_customers_invoicing', 'invoice_each');

        $this->postJson($this->companyPath().'/invoices/from-delivery-notes/each', ['deliveryNoteIds' => [$net, $included]]);

        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->arrayAt($this->json(), 'invoiceIds'));
    }

    /** A product's price is kept net: copied beside the ones typed tax included, it would be read as holding its tax. */
    public function testAProductsLineStatesItsPriceOnADocumentTypedTaxIncluded(): void
    {
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $product = Product::create($this->company, 'VIS-6', new ProductDetails('Vis 6', null, ProductKind::Goods, '100'), $piece, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();
        $unpriced = ['customerId' => $this->customerId, 'lines' => [['productId' => $product->getId()->toRfc4122(), 'quantity' => '1']]];
        foreach (['quotes', 'delivery-notes', 'invoices'] as $documents) {
            $this->postJson($this->companyPath().'/'.$documents, $unpriced);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $documents);
        }

        $this->replacePort(FiscalPresets::class, $this->included->read());
        foreach (['quotes', 'delivery-notes', 'invoices'] as $documents) {
            $this->postJson($this->companyPath().'/'.$documents, $unpriced);
            $this->assertRefused('lines[0].unitPriceNet', 'price_typed_tax_included');
        }
    }

    /** 119 and 238 typed, 35.700 off the whole: 321.300 to pay, tax included, of which 270.000 net. */
    public function testItsDiscountIsPrintedAndCheckedInTheTermsItWasTypedIn(): void
    {
        $this->client->disableReboot();
        $net = $this->draft('invoices');
        $this->replacePort(FiscalPresets::class, $this->included->read());
        $header = ['discountAmount' => '35.7'];
        $printed = [];
        foreach (['quotes', 'delivery-notes', 'invoices'] as $documents) {
            $body = $this->body($documents, 2) + ('delivery-notes' === $documents ? [] : $header);
            $this->postJson($this->companyPath().'/'.$documents, $body);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $printed[$documents] = $this->printed($documents, $this->stringAt($this->json(), 'id'));
        }
        foreach ($printed as $documents => $html) {
            self::assertStringContainsString('Prix unitaire TTC', $html, $documents);
            self::assertStringNotContainsString('Prix unitaire HT', $html, $documents);
        }
        foreach (['quotes', 'invoices'] as $documents) {
            self::assertMatchesRegularExpression('#<td>Total HT</td><td class="number">270,000</td>#u', $printed[$documents], $documents);
            self::assertMatchesRegularExpression('#<td>Remise TTC, déjà déduite</td><td class="number">\D{0,3}35,700</td>#u', $printed[$documents], $documents);
            self::assertStringNotContainsString('Total HT après remise', $printed[$documents], 'the total above is already after it');
        }
        self::assertStringContainsString('Prix unitaire HT', $this->printed('invoices', $this->stringAt($net, 'id')));

        $this->postJson($this->companyPath().'/invoices', $header + $this->body('invoices', 2));
        $invoice = $this->stringAt($this->json(), 'id');
        $this->issue($invoice);
        self::assertSame([], $this->dataFindings(), 'an issued invoice discounted tax included adds up');
        $this->postJson($this->companyPath().'/invoices/'.$invoice.'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->stringAt($this->json(), 'id');
        self::assertSame(['inclusive', '-270.000', '-51.300'], $this->basisOf($this->json()));
        $this->issue($credit);
        self::assertSame([], $this->dataFindings(), 'nor does the credit note giving it back whole');
    }

    private function issue(string $invoice): void
    {
        $this->postJson($this->companyPath().'/invoices/'.$invoice.'/issue', null);
        self::assertResponseIsSuccessful();
    }

    /** @return list<string> */
    private function dataFindings(): array
    {
        $this->em()->clear();
        $found = array_filter(
            static::getContainer()->get(RunDataChecks::class)->findings(),
            fn (DataFinding $finding): bool => $finding->companyId?->equals($this->company->getId()) ?? false,
        );

        return array_values(\array_map(static fn (DataFinding $finding): string => "$finding->check: $finding->detail", $found));
    }

    private function printed(string $documents, string $id): string
    {
        $renderer = static::getContainer()->get(FakePdfRenderer::class);
        $this->client->request('GET', $this->companyPath().'/'.$documents.'/'.$id.'/pdf');
        self::assertResponseIsSuccessful();
        $html = end($renderer->rendered);
        self::assertIsString($html);

        return $html;
    }

    private function assertRefused(string $field, string $reason): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([[$field, $reason]], \array_map(static fn (array $refusal): array => [$refusal['propertyPath'], $refusal['reason']], $this->refusals()));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{mixed, mixed, mixed}
     */
    private function basisOf(array $document): array
    {
        return [$document['taxBasis'] ?? null, $document['subtotalNet'] ?? null, $document['totalTax'] ?? null];
    }

    /** @return array<string, mixed> */
    private function read(string $documents, string $id): array
    {
        $this->getJson($this->companyPath().'/'.$documents.'/'.$id);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    private function acceptedQuote(): string
    {
        $id = $this->stringAt($this->draft('quotes'), 'id');
        foreach (['send', 'accept'] as $step) {
            $this->postJson($this->companyPath().'/quotes/'.$id.'/'.$step, []);
            self::assertResponseIsSuccessful();
        }

        return $id;
    }

    private function validatedNote(): string
    {
        $id = $this->stringAt($this->draft('delivery-notes'), 'id');
        $this->postJson($this->companyPath().'/delivery-notes/'.$id.'/validate', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @return array<string, mixed> */
    private function draft(string $documents): array
    {
        $this->postJson($this->companyPath().'/'.$documents, $this->body($documents));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->json();
    }

    /** @return array<string, mixed> a piece typed at 119, with VAT 19 %, then two of them on a second line */
    private function body(string $documents, int $lines = 1): array
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        $vat = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);

        $line = ['description' => 'Vis', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '119', 'taxComponentIds' => [$vat->getId()->toRfc4122()]];

        return ['customerId' => $this->customerId, 'lines' => \array_map(static fn (int $quantity): array => $line + ['quantity' => (string) $quantity], range(1, $lines))]
            + ('invoices' === $documents ? ['documentTaxComponentIds' => []] : []);
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
