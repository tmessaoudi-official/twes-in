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
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * An establishment opened by mistake is deleted through the records engine with its series, its empty places and its
 * own settings, and comes back as it was; one that served is refused, naming what holds it, and is switched off instead:
 * what names it goes on with it, and nothing new may.
 */
final class EstablishmentRemovalTest extends ApiTestCase
{
    private const array ALL = ['company.settings', 'company.remove', 'customer.read', 'product.read', 'product.write', 'stock.read', 'stock.write', 'quote.read', 'quote.write', 'invoice.read', 'invoice.write', 'delivery_note.read', 'delivery_note.write', 'delivery_note.validate', 'purchase.read', 'purchase.write', 'vendor.read'];

    /** What goes with an establishment, each by the column naming it. */
    private const array GOING = ['establishment' => 'id', 'numbering_series' => 'establishment_id', 'stock_location' => 'establishment_id', 'product_home_location' => 'establishment_id', 'product_reorder_point' => 'establishment_id'];

    private Company $company;
    private string $sfax;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        $this->createUser('shop@twes.local', 'password-1234', $this->company, ['company.read', ...self::ALL], 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('establishments'), ['code' => '001', 'name' => 'Agence de Sfax']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sfax = $this->stringAt($this->json(), 'id');
    }

    public function testAnEstablishmentOpenedByMistakeGoesWithWhatIsItsOwnAndComesBackAsItWas(): void
    {
        $rack = $this->aLocation('R1');
        $product = $this->aProduct();
        $this->sendJson('PUT', $this->path("products/$product/home-locations/{$this->sfax}"), ['locationIds' => [$rack], 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path("products/$product/reorder-points/{$this->sfax}"), ['quantity' => '4', 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseIsSuccessful();
        $this->em()->getConnection()->insert('setting', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'level' => 'establishment', 'level_id' => $this->settingLevel(), 'key' => 'customer_screen.show_stock', 'value' => 'true', 'updated_at' => '2026-10-20 08:00:00']);
        $before = $this->rows();
        foreach ($before as $table => $held) {
            self::assertNotSame([], $held, "$table holds something of it");
        }

        $removal = $this->removed();

        self::assertSame(array_fill_keys(array_keys($before), []), $this->rows());
        $this->getJson($this->path('establishments'));
        self::assertSame(['000'], array_column($this->jsonList(), 'code'));
        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->rows());
    }

    /** Another series given its numbers meanwhile: said at the restore, never at the issue they would collide on. */
    public function testOneWhoseNumbersAnotherSeriesTookMeanwhileIsNotPutBack(): void
    {
        $removal = $this->removed();
        $own = $this->em()->getConnection()->fetchAssociative("SELECT id, version, next_number FROM numbering_series WHERE company_id = ? AND document_type = 'quote'", [$this->companyId()]);
        self::assertIsArray($own);
        $this->sendJson('PUT', $this->path('numbering-series/'.$this->stringAt($own, 'id')), ['format' => '001-DEV-{YYYY}-{MM}-{SEQ:5}', 'resetPeriod' => 'yearly', 'nextNumber' => $own['next_number'], 'version' => $own['version']]);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path("record-removals/$removal/restore"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['restore_conflict', 'numbering_series'], [$this->json()['error'], $this->json()['table']]);
        self::assertSame([], $this->rows()['establishment'], 'nothing of it came back');
    }

    /**
     * Another series gave its numbers under a format it has left since: the formats in force share nothing, and the
     * documents do. Held on every way a series takes those numbers up: put back, opened under the code, given the code.
     */
    public function testNumbersDocumentsAlreadyCarryAreTakenUpByNoOtherEstablishment(): void
    {
        $removal = $this->removed();
        $own = $this->em()->getConnection()->fetchAssociative("SELECT id, format, establishment_id FROM numbering_series WHERE company_id = ? AND document_type = 'quote'", [$this->companyId()]);
        self::assertIsArray($own);
        [$series, $format, $head] = [$this->stringAt($own, 'id'), $this->stringAt($own, 'format'), $this->stringAt($own, 'establishment_id')];
        $this->quotesWrittenAs($series, '001-DEV-{YYYY}-{MM}-{SEQ:5}');
        $this->postJson($this->path('quotes'), ['establishmentId' => $head, 'lines' => [['productId' => $this->aProduct(), 'quantity' => '1']]] + $this->document());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('quotes/'.$this->stringAt($this->json(), 'id').'/send'), null);
        self::assertResponseIsSuccessful();
        $given = $this->stringAt($this->json(), 'number');
        self::assertStringStartsWith('001-DEV-', $given);
        $this->quotesWrittenAs($series, $format);

        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'restore_numbers_given', 'table' => 'numbering_series', 'next' => $given, 'last' => $given], $this->json());
        self::assertSame([], $this->rows()['establishment'], 'nothing of it came back');

        $refused = ['establishment_numbers_given', ['next' => $given, 'last' => $given]];
        $this->postJson($this->path('establishments'), ['code' => '001', 'name' => 'Agence de Sousse']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refused, $this->refusalOf('code'));
        $this->postJson($this->path('establishments'), ['code' => '002', 'name' => 'Agence de Sousse']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->revise($this->stringAt($this->json(), 'id'), ['code' => '001', 'name' => 'Agence de Sousse', 'isDefault' => false, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refused, $this->refusalOf('code'));
    }

    private function quotesWrittenAs(string $series, string $format): void
    {
        $held = $this->em()->getConnection()->fetchAssociative('SELECT version, next_number, reset_period FROM numbering_series WHERE id = ?', [$series]);
        self::assertIsArray($held);
        $this->sendJson('PUT', $this->path("numbering-series/$series"), ['format' => $format, 'resetPeriod' => $held['reset_period'], 'nextNumber' => $held['next_number'], 'version' => $held['version']]);
        self::assertResponseIsSuccessful();
    }

    public function testOneADocumentOrAFloorNamesIsRefusedNamingEach(): void
    {
        $document = $this->document();
        foreach ([
            'quotes' => $document,
            'invoices' => $document,
            'delivery-notes' => $document,
            'purchase-orders' => $this->order(),
            'stock-floors' => $this->floor(),
            'stock-movements' => ['operation' => 'receive', 'productId' => $this->aProduct('CLE-11'), 'locationId' => $this->aLocation('Q1'), 'quantity' => '1'],
        ] as $resource => $body) {
            $this->postJson($this->path($resource), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $resource);
        }

        self::assertEqualsCanonicalizing([
            ['quote', 'establishment_id', 1],
            ['invoice', 'establishment_id', 1],
            ['delivery_note', 'establishment_id', 1],
            ['purchase_order', 'establishment_id', 1],
            ['venue_area', 'establishment_id', 1],
            ['stock_movement', 'location_id', 1],
        ], $this->refusedNaming());
    }

    /** Its number is outside, on a document since erased: an establishment opened under that code would give it again. */
    public function testOneWhoseSeriesHasNumberedADocumentIsRefusedThoughTheDocumentIsGone(): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE numbering_series SET next_number = 5, last_reset_year = 2026 WHERE establishment_id = ? AND document_type = 'quote'", [$this->sfax]);

        self::assertSame([['numbering_series', 'establishment_id', 1]], $this->refusedNaming());
        self::assertCount(1, $this->rows()['establishment']);
    }

    /** The default one is no record a person deletes, and whoever may not delete one meets the 404 a stranger would. */
    public function testTheDefaultOneStaysAndDeletingTakesItsOwnPermission(): void
    {
        $default = $this->em()->getConnection()->fetchOne('SELECT id FROM establishment WHERE company_id = ? AND is_default', [$this->companyId()]);
        $this->postJson($this->path('record-removals'), ['subject' => 'establishment', 'ids' => [$default]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->createUser('manager@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'company.settings'], 'manager');
        $this->login('manager@twes.local', 'password-1234');
        $this->postJson($this->path('record-removals'), ['subject' => 'establishment', 'ids' => [$this->sfax]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM establishment WHERE company_id = ?', [$this->companyId()]));
    }

    public function testTheDefaultOneIsNeverSwitchedOffNorHandedTheRoleSwitchedOff(): void
    {
        $this->getJson($this->path('establishments'));
        $default = array_find($this->jsonList(), static fn (array $row): bool => true === $row['isDefault']) ?? self::fail('no default');
        $this->revise($this->stringAt($default, 'id'), ['code' => '000', 'name' => 'Quincaillerie', 'isDefault' => true, 'isActive' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['default_active', []], $this->refusalOf('isActive'));

        $this->revise($this->sfax, ['code' => '001', 'name' => 'Agence de Sfax', 'isDefault' => true, 'isActive' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['default_active', []], $this->refusalOf('isActive'));
        self::assertSame('000', $this->em()->getConnection()->fetchOne('SELECT code FROM establishment WHERE company_id = ? AND is_default', [$this->companyId()]));
    }

    public function testOneSwitchedOffIsNamedByNothingNewAndEachRefusalSaysWhich(): void
    {
        $product = $this->aProduct();
        [$quote, $order, $floor] = [$this->document(), $this->order(), $this->floor()];
        $this->switchedOff();

        foreach ([
            'quotes' => $quote,
            'invoices' => $quote,
            'delivery-notes' => $quote,
            'purchase-orders' => $order,
            'stock-floors' => $floor,
            'stock-locations' => ['establishmentId' => $this->sfax, 'parentId' => null, 'kind' => 'zone', 'code' => 'Z9', 'name' => 'Zone 9'],
        ] as $resource => $body) {
            $this->postJson($this->path($resource), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resource);
            self::assertSame(['establishment_deactivated', ['code' => '001', 'name' => 'Agence de Sfax']], $this->refusalOf('establishmentId'), $resource);
        }
        $this->sendJson('PUT', $this->path("products/$product/reorder-points/{$this->sfax}"), ['quantity' => '4', 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['establishment_deactivated', ['code' => '001', 'name' => 'Agence de Sfax']], $this->refusalOf('establishmentId'));
    }

    /** What was begun there is finished there, and the screens still say its name. */
    public function testWhatNamesOneSwitchedOffGoesOnWithIt(): void
    {
        $document = $this->document();
        $opened = [];
        foreach (['quotes' => 'quote', 'invoices' => 'invoice', 'delivery-notes' => 'delivery_note'] as $resource => $table) {
            $this->postJson($this->path($resource), $document);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $opened[$resource] = [$table, $this->stringAt($this->json(), 'id')];
        }
        $order = $this->order();
        $this->postJson($this->path('purchase-orders'), $order);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $ordered = $this->stringAt($this->json(), 'id');
        $product = $this->aProduct('CLE-12');
        $this->sendJson('PUT', $this->path("products/$product/reorder-points/{$this->sfax}"), ['quantity' => '4', 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseIsSuccessful();
        $this->switchedOff();

        foreach ($opened as $resource => [$table, $id]) {
            $this->sendJson('PUT', $this->path("$resource/$id"), ['customerReference' => 'BC-7', 'version' => $this->storedVersion($table, $id)] + $document);
            self::assertResponseIsSuccessful();
            self::assertSame($this->sfax, $this->json()['establishmentId'], $resource);
        }
        $this->sendJson('PUT', $this->path("purchase-orders/$ordered"), ['remarksPrinted' => 'Le matin', 'version' => $this->storedVersion('purchase_order', $ordered)] + $order);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path("products/$product/reorder-points/{$this->sfax}"), ['quantity' => '6', 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path("products/$product/reorder-points"));
        self::assertCount(2, $this->jsonList(), 'the point it holds is still read');
        $this->getJson($this->path("products/{$this->aProduct('CLE-13')}/reorder-points"));
        self::assertCount(1, $this->jsonList(), 'and none is offered there to a product without one');
        foreach (['quote-options', 'invoice-options', 'delivery-note-options', 'stock-options'] as $options) {
            $this->getJson($this->path($options));
            self::assertResponseIsSuccessful();
            self::assertSame(['000' => true, '001' => false], array_column($this->arrayAt($this->json(), 'establishments'), 'isActive', 'code'), $options);
        }
    }

    /** The customer accepted it there: it is delivered and invoiced there, and only a quote made anew asks for another place. */
    public function testAQuoteAcceptedAtOneSwitchedOffSinceIsDeliveredAndInvoicedThere(): void
    {
        $body = ['lines' => [['productId' => $this->aProduct(), 'quantity' => '2']]] + $this->document();
        $this->postJson($this->path('quotes'), $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $quote = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("quotes/$quote/send"), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path("quotes/$quote/accept"), ['answeredOn' => null]);
        self::assertResponseIsSuccessful();
        $this->switchedOff();

        $this->postJson($this->path("quotes/$quote/delivery-notes"), ['quantities' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($this->sfax, $this->json()['establishmentId']);
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices/from-delivery-notes'), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($this->sfax, $this->json()['establishmentId']);

        $this->postJson($this->path("quotes/$quote/duplicate"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['establishment_deactivated', ['code' => '001', 'name' => 'Agence de Sfax']], $this->refusalOf('establishmentId'));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $connection = $this->em()->getConnection();
        $rows = ['setting' => $connection->fetchAllAssociative("SELECT * FROM setting WHERE level = 'establishment' AND level_id = ? ORDER BY id", [$this->settingLevel()])];
        foreach (self::GOING as $table => $column) {
            $rows[$table] = $connection->fetchAllAssociative("SELECT * FROM $table WHERE $column = ? ORDER BY id", [$this->sfax]);
        }

        return $rows;
    }

    private function settingLevel(): string
    {
        return SettingAddress::establishment($this->company, Uuid::fromString($this->sfax))->levelId;
    }

    private function removed(): string
    {
        $this->postJson($this->path('record-removals'), ['subject' => 'establishment', 'ids' => [$this->sfax]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return list<array{mixed, mixed, mixed}> what the refusal says still holds the establishment */
    private function refusedNaming(): array
    {
        $this->postJson($this->path('record-removals'), ['subject' => 'establishment', 'ids' => [$this->sfax]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $records = $this->arrayAt($this->json(), 'records');
        self::assertIsArray($records[0] ?? null);
        $uses = $records[0]['uses'] ?? null;
        self::assertIsArray($uses);

        return \array_map(static fn (mixed $use): array => \is_array($use) ? [$use['table'] ?? null, $use['column'] ?? null, $use['count'] ?? null] : [null, null, null], array_values($uses));
    }

    private function switchedOff(): void
    {
        $this->revise($this->sfax, ['code' => '001', 'name' => 'Agence de Sfax', 'isDefault' => false, 'isActive' => false]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['isActive']);
    }

    /** @param array<string, mixed> $body */
    private function revise(string $id, array $body): void
    {
        $this->sendJson('PUT', $this->path("establishments/$id"), ['version' => $this->storedVersion('establishment', $id), ...$body]);
    }

    /** @return array<string, mixed> a draft at Sfax, as any of the three documents takes it */
    private function document(): array
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->theCompany(), 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return ['customerId' => $customer->getId()->toRfc4122(), 'establishmentId' => $this->sfax, 'lines' => []];
    }

    /** @return array<string, mixed> */
    private function order(): array
    {
        $vendor = Vendor::create($this->theCompany(), 'FRN-0001', new VendorProfile('Quincaillerie du Sud'), self::heldNow());
        $this->em()->persist($vendor);
        $this->em()->flush();

        return ['vendorId' => $vendor->getId()->toRfc4122(), 'establishmentId' => $this->sfax, 'lines' => [['productId' => $this->aProduct('VIS-1'), 'quantity' => '10']]];
    }

    /** @return array<string, mixed> */
    private function floor(): array
    {
        return ['establishmentId' => $this->sfax, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15'];
    }

    private function aLocation(string $code): string
    {
        $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->sfax, 'parentId' => null, 'kind' => 'zone', 'code' => $code, 'name' => "Zone $code"]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function aProduct(string $reference = 'CLE-10'): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->theCompany(), $reference, new ProductDetails($reference, null, ProductKind::Goods, '10'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function theCompany(): Company
    {
        return $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->companyId().'/'.$rest;
    }
}
