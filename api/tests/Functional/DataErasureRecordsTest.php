<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Erasure\Application\EndDueErasures;
use App\Erasure\Application\ErasureCatalogue;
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
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Realtime\LiveChangesAnswer;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesPictures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Effacer des données », its « Produits et tarifs », « Clients » and « Fournisseurs »: what nothing names goes with
 * all that belongs to it; what a document, an expense, a stock movement or a purchase names is switched off instead, so
 * the books keep naming it; and the undo puts back the ones and switches the others on again.
 */
final class DataErasureRecordsTest extends ApiTestCase
{
    use MakesPictures;

    private const string PASSWORD = 'password-1234';
    /** Every table the three parts reach, compared row for row before an erasure and after its undo. */
    private const array TABLES = [
        'product', 'product_barcode', 'product_vendor', 'product_photo', 'product_cost_change', 'product_home_location',
        'product_reorder_point', 'price_list', 'price_list_item', 'customer', 'contact', 'vendor', 'setting',
    ];

    private Company $company;
    /** @var array<string, string> each record's id by its number or reference */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        foreach (['CLI-FACTURE' => 'Carthage Conseil', 'CLI-LIBRE' => 'Sfax Bâtiment'] as $number => $name) {
            $this->aCustomer($number, $name);
        }
        foreach (['ART-VENDU', 'ART-LIBRE'] as $reference) {
            $this->aProduct($reference);
        }
        foreach (['F-DEPENSE' => 'Sotumag', 'F-LIBRE' => 'Visserie du Sud'] as $number => $name) {
            $this->aVendor($number, $name);
        }
        $this->em()->flush();
        $this->createUser('owner@twes.local', self::PASSWORD, $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        $this->stepUp(self::PASSWORD);
    }

    public function testAProductADocumentNamesIsSwitchedOffAndTheOthersGoWithAllThatIsTheirsAndEveryPriceList(): void
    {
        $this->belongings();
        $this->issued($this->invoice('CLI-FACTURE', 'ART-VENDU'));
        $before = $this->snapshot();

        self::assertEquals(['products' => 1, 'archived' => 1, 'price_lists' => 2], $this->previewOf('products'));
        $erasure = $this->erased(['products']);

        self::assertEquals(['products' => ['products' => 1, 'archived' => 1, 'price_lists' => 2]], $erasure['counts']);
        self::assertSame([['ART-VENDU', false]], $this->numbersOf('product', 'reference'));
        foreach (['product_barcode', 'product_vendor', 'product_photo', 'product_cost_change', 'product_home_location', 'product_reorder_point', 'price_list', 'price_list_item'] as $table) {
            self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM $table WHERE company_id = '{$this->companyId()}'"), "$table went with the product");
        }
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM setting WHERE level = 'product' AND company_id = '{$this->companyId()}'"));
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM setting WHERE level = 'customer' AND company_id = '{$this->companyId()}'"), 'another record\'s setting is not the product\'s');
        self::assertSame([['CLI-FACTURE', true], ['CLI-LIBRE', true]], $this->numbersOf('customer', 'number'));

        $this->undone($erasure);
        self::assertSame($this->switchedOffAndOn($before, 'product', 'ART-VENDU'), $this->snapshot(), 'everything is back, the one switched off is on again, another version for whoever had it open');
    }

    public function testACustomerADocumentNamesIsSwitchedOffAndTheOthersGoWithTheirContactsSettingsAndPriceLists(): void
    {
        $this->belongings();
        $this->issued($this->invoice('CLI-FACTURE', 'ART-VENDU'));
        $before = $this->snapshot();

        self::assertSame(['customers' => 1, 'archived' => 1, 'price_lists' => 1], $this->previewOf('customers'));
        $erasure = $this->erased(['customers']);

        self::assertEquals(['customers' => ['customers' => 1, 'archived' => 1, 'price_lists' => 1]], $erasure['counts']);
        self::assertSame([['CLI-FACTURE', false]], $this->numbersOf('customer', 'number'));
        self::assertSame(['Karim'], $this->texts("SELECT first_name FROM contact WHERE company_id = '{$this->companyId()}'"), 'the one switched off keeps its contacts');
        self::assertSame(['Tous'], $this->texts("SELECT name FROM price_list WHERE company_id = '{$this->companyId()}'"), 'a list made for the erased customer never becomes everybody\'s');
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM price_list_item WHERE company_id = '{$this->companyId()}'"));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM setting WHERE level = 'customer' AND company_id = '{$this->companyId()}'"));

        $this->undone($erasure);
        self::assertSame($this->switchedOffAndOn($before, 'customer', 'CLI-FACTURE'), $this->snapshot());
    }

    public function testAVendorAnExpenseNamesIsSwitchedOffAndTheOthersGoWithTheirLinksToProducts(): void
    {
        $this->belongings();
        $this->expense('F-DEPENSE');
        $before = $this->snapshot();

        self::assertSame(['vendors' => 1, 'archived' => 1], $this->previewOf('vendors'));
        $erasure = $this->erased(['vendors']);

        self::assertEquals(['vendors' => ['vendors' => 1, 'archived' => 1]], $erasure['counts']);
        self::assertSame([['F-DEPENSE', false]], $this->numbersOf('vendor', 'number'));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM product_vendor WHERE company_id = '{$this->companyId()}'"));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM product_barcode WHERE company_id = '{$this->companyId()}'"), 'a vendor\'s own code reads nothing without them');
        self::assertSame([['ART-LIBRE', true], ['ART-VENDU', true]], $this->numbersOf('product', 'reference'));

        $this->undone($erasure);
        self::assertSame($this->switchedOffAndOn($before, 'vendor', 'F-DEPENSE'), $this->snapshot());
    }

    /** Each kind of record that names one keeps it: were one forgotten, the erasure would take what it still names. */
    #[DataProvider('whatNamesARecord')]
    public function testWhateverStaysAndNamesARecordKeepsItSwitchedOff(string $part, string $table, string $column, string $names): void
    {
        $connection = $this->em()->getConnection();
        $id = $this->ids[$names];
        match ("$table.$column") {
            'invoice.customer_id', 'invoice_line.product_id' => $this->invoice('CLI-LIBRE', 'ART-LIBRE'),
            'quote.customer_id', 'quote_line.product_id' => $this->quote('CLI-LIBRE', 'ART-LIBRE'),
            'delivery_note.customer_id', 'delivery_note_line.product_id' => $this->deliveryNote('CLI-LIBRE', 'ART-LIBRE'),
            'purchase_order.vendor_id', 'purchase_order_line.product_id' => $this->order('F-LIBRE', 'ART-LIBRE'),
            'stock_movement.vendor_id', 'stock_movement.product_id' => $this->receipt('F-LIBRE', 'ART-LIBRE'),
            'stock_lot.product_id' => $connection->insert('stock_lot', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $id, 'code' => 'L-1', 'created_at' => self::apiNow()]),
            'expense.vendor_id' => $this->expense('F-LIBRE'),
            'product_cost_change.vendor_id' => $connection->insert('product_cost_change', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $this->ids['ART-LIBRE'], 'vendor_id' => $id, 'old_cost' => null, 'new_cost' => '0.300', 'source' => 'edit', 'at' => self::apiNow()]),
            default => self::fail("$table.$column is written by nothing here"),
        };
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM $table WHERE $column = '$id'"), 'the case holds what it says');

        self::assertSame(1, $this->previewOf($part)['archived'] ?? null);
        $this->erased([$part]);

        self::assertSame([[$names, false]], $this->numbersOf(rtrim($part, 's'), 'products' === $part ? 'reference' : 'number'));
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM $table WHERE $column = '$id'"), 'still named');
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function whatNamesARecord(): iterable
    {
        foreach (['invoice', 'quote', 'delivery_note'] as $document) {
            yield "the customer of a $document" => ['customers', $document, 'customer_id', 'CLI-LIBRE'];
            yield "the product of a $document" => ['products', $document.'_line', 'product_id', 'ART-LIBRE'];
        }
        yield 'the vendor of an order' => ['vendors', 'purchase_order', 'vendor_id', 'F-LIBRE'];
        yield 'the product of an order' => ['products', 'purchase_order_line', 'product_id', 'ART-LIBRE'];
        yield 'the vendor of goods received' => ['vendors', 'stock_movement', 'vendor_id', 'F-LIBRE'];
        yield 'the product of goods received' => ['products', 'stock_movement', 'product_id', 'ART-LIBRE'];
        yield 'the product of a lot' => ['products', 'stock_lot', 'product_id', 'ART-LIBRE'];
        yield 'the vendor of an expense' => ['vendors', 'expense', 'vendor_id', 'F-LIBRE'];
        yield 'the vendor of a past purchase' => ['vendors', 'product_cost_change', 'vendor_id', 'F-LIBRE'];
    }

    /**
     * Chosen with « Brouillons et devis », a record only a draft names goes with it; chosen alone it is switched off. The
     * page counts what is chosen together as it would go together, and each part of its list as it would go alone.
     */
    public function testARecordOnlyADraftNamesGoesWithTheDraftsAndIsSwitchedOffWithoutThem(): void
    {
        $this->belongings();
        $this->invoice('CLI-LIBRE', 'ART-LIBRE');
        $this->quote('CLI-LIBRE', 'ART-LIBRE');
        $before = $this->snapshot();

        self::assertEquals(['products' => 1, 'archived' => 1, 'price_lists' => 2], $this->previewOf('products'));
        $this->getJson($this->path('data-erasure').'?parts[]=customers&parts[]=products&parts[]=drafts');
        self::assertResponseIsSuccessful();
        self::assertEquals([
            ['part' => 'drafts', 'counts' => ['drafts' => 1, 'quotes' => 1]],
            ['part' => 'products', 'counts' => ['products' => 2, 'archived' => 0, 'price_lists' => 2]],
            ['part' => 'customers', 'counts' => ['customers' => 2, 'archived' => 0, 'price_lists' => 0]],
        ], $this->json()['parts'], 'and each list is counted once');

        $erasure = $this->erased(['customers', 'products', 'drafts']);
        self::assertSame([[], [], 0], [$this->numbersOf('customer', 'number'), $this->numbersOf('product', 'reference'), $this->rowsOf("SELECT COUNT(*) FROM invoice WHERE company_id = '{$this->companyId()}'")]);

        $this->undone($erasure);
        self::assertSame($before, $this->snapshot());
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM invoice_line WHERE product_id = '{$this->ids['ART-LIBRE']}'"));
    }

    public function testThePreviewRefusesAPartItDoesNotKnow(): void
    {
        $this->getJson($this->path('data-erasure').'?parts[]=nothing_of_the_kind');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['unknown_part', ['part' => 'nothing_of_the_kind']], $this->refusalOf('parts'));
    }

    public function testTheThreePartsGoTogetherAndComeBackTogether(): void
    {
        $this->belongings();
        $this->issued($this->invoice('CLI-FACTURE', 'ART-VENDU'));
        $this->expense('F-DEPENSE');
        $before = $this->snapshot();

        $erasure = $this->erased(['products', 'customers', 'vendors']);

        self::assertSame([[['ART-VENDU', false]], [['CLI-FACTURE', false]], [['F-DEPENSE', false]]], [$this->numbersOf('product', 'reference'), $this->numbersOf('customer', 'number'), $this->numbersOf('vendor', 'number')]);
        $this->undone($erasure);
        self::assertSame($this->switchedOffAndOn($this->switchedOffAndOn($this->switchedOffAndOn($before, 'product', 'ART-VENDU'), 'customer', 'CLI-FACTURE'), 'vendor', 'F-DEPENSE'), $this->snapshot());
    }

    /** The largest erasure there is: its answer still names all it changed, and another company keeps every row. */
    public function testEveryPartAtOnceTellsEveryKindAndLeavesAnotherCompanyAlone(): void
    {
        $this->belongings();
        $mine = $this->company;
        $this->company = $this->createCompany('Voisin');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->aCustomer('VOISIN', 'Voisin Bâtiment');
        $this->aProduct('VOISIN');
        $this->aVendor('VOISIN', 'Voisin Gros');
        $this->em()->flush();
        $theirs = $this->snapshot();
        self::assertCount(1, $theirs['product']);
        [$voisin, $this->company] = [$this->company, $mine];

        $this->postJson($this->path('data-erasures'), ['parts' => ErasureCatalogue::PARTS], server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $kinds = $this->json()['kinds'];
        self::assertIsArray($kinds);
        self::assertContains('vendor', $kinds);
        $named = json_decode($this->client->getResponse()->headers->get(LiveChangesAnswer::HEADER) ?? '[]', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($named);
        self::assertSame([], array_diff(Rows::texts(array_values($kinds)), Rows::texts(array_column($named, 'kind'))), 'the answer tells this tab every kind');
        $this->company = $voisin;
        self::assertSame($theirs, $this->snapshot());
    }

    /**
     * A customer merged away that an issued document still names stands for the one kept, which stays with it; one
     * merged away that nothing names goes. Neither is counted: no list shows them.
     */
    public function testACustomerKeptByOneMergedIntoItStaysAndNoOneMergedAwayIsCounted(): void
    {
        $this->aCustomer('CLI-DOUBLE', 'Carthage Conseil');
        $this->aCustomer('CLI-DOUBLE-2', 'Sfax Bâtiment');
        $this->em()->flush();
        $this->issued($this->invoice('CLI-DOUBLE', 'ART-VENDU'));
        $this->merged('CLI-FACTURE', 'CLI-DOUBLE');
        $this->merged('CLI-LIBRE', 'CLI-DOUBLE-2');

        self::assertSame(['customers' => 1, 'archived' => 1, 'price_lists' => 0], $this->previewOf('customers'));
        $erasure = $this->erased(['customers']);

        self::assertSame([['CLI-DOUBLE', false], ['CLI-FACTURE', false]], $this->numbersOf('customer', 'number'));
        $this->undone($erasure);
        self::assertSame([['CLI-DOUBLE', false], ['CLI-DOUBLE-2', false], ['CLI-FACTURE', true], ['CLI-LIBRE', true]], $this->numbersOf('customer', 'number'));
    }

    /** One already switched off, or switched on by a person since, is left as they left it. */
    public function testTheUndoSwitchesOnOnlyWhatTheErasureSwitchedOff(): void
    {
        $this->issued($this->invoice('CLI-FACTURE', 'ART-VENDU'));
        $this->issued($this->invoice('CLI-LIBRE', 'ART-VENDU'));
        $this->customerSwitchedOff($this->ids['CLI-LIBRE']);

        self::assertSame(['customers' => 0, 'archived' => 1, 'price_lists' => 0], $this->previewOf('customers'));
        $erasure = $this->erased(['customers']);
        $this->undone($erasure);

        self::assertSame([['CLI-FACTURE', true], ['CLI-LIBRE', false]], $this->numbersOf('customer', 'number'));
    }

    /** A record switched off by an erasure and merged into another since stands for that other: it is not switched on. */
    public function testARecordMergedAwaySinceStaysMergedAfterTheUndo(): void
    {
        $this->issued($this->invoice('CLI-FACTURE', 'ART-VENDU'));
        $erasure = $this->erased(['customers']);
        $this->aCustomer('CLI-NEUF', 'Carthage Conseil');
        $this->em()->flush();
        $this->merged('CLI-NEUF', 'CLI-FACTURE');

        $this->undone($erasure);

        self::assertSame([['CLI-FACTURE', false], ['CLI-LIBRE', true], ['CLI-NEUF', true]], $this->numbersOf('customer', 'number'));
    }

    /** What an undo may not put back is said by its kind, and nothing comes back by halves. */
    public function testTheUndoSaysWhatStandsInTheWayOfARecord(): void
    {
        $erasure = $this->erased(['customers']);
        $this->aCustomer('CLI-LIBRE', 'Autre');
        $this->em()->flush();

        $this->postJson($this->path('data-erasures/'.$this->stringAt($erasure, 'id').'/undo'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'erasure_conflict', 'table' => 'customer'], $this->json());
        self::assertSame([['CLI-LIBRE', true]], $this->numbersOf('customer', 'number'));
    }

    /** The bin's undo of a merge whose records an erasure took is refused in words until the erasure is undone. */
    public function testAMergeWhoseRecordsWereErasedIsUndoneOnlyAfterTheErasure(): void
    {
        $this->aCustomer('CLI-DOUBLE', 'Sfax Bâtiment');
        $this->em()->flush();
        $merge = $this->merged('CLI-LIBRE', 'CLI-DOUBLE');
        $erasure = $this->erased(['customers']);

        $this->postJson($this->path("record-removals/$merge/restore"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $this->client->getResponse()->getContent());

        $this->undone($erasure);
        $this->postJson($this->path("record-removals/$merge/restore"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([['CLI-DOUBLE', true], ['CLI-FACTURE', true], ['CLI-LIBRE', true]], $this->numbersOf('customer', 'number'));
    }

    public function testAtItsEndTheErasedProductsPhotosGoWithTheirFiles(): void
    {
        $this->belongings();
        $files = $this->rowsOf("SELECT COUNT(*) FROM file WHERE company_id = '{$this->companyId()}'");
        self::assertSame(3, $files);
        $erasure = $this->stringAt($this->erased(['products']), 'id');
        self::assertSame($files, $this->rowsOf("SELECT COUNT(*) FROM file WHERE company_id = '{$this->companyId()}'"), 'kept while the erasure may be undone');

        $this->moveClock('+24 hours');
        try {
            static::getContainer()->get(EndDueErasures::class)->handle();
        } finally {
            $this->clockBack();
        }

        self::assertSame(['final', 0, 0], [$this->texts("SELECT state FROM data_erasure WHERE id = '$erasure'")[0] ?? null, $this->rowsOf('SELECT COUNT(*) FROM data_erasure_row'), $this->rowsOf("SELECT COUNT(*) FROM file WHERE company_id = '{$this->companyId()}'")]);
    }

    /**
     * @param array<string, mixed> $columns
     *
     * @return array<string, mixed> a row of this company's
     */
    private function row(array $columns): array
    {
        return ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), ...$columns];
    }

    /** A row of each table that belongs to a record nothing names, and what the two others keep. */
    private function belongings(): void
    {
        $connection = $this->em()->getConnection();
        $company = $this->companyId();
        $at = self::apiNow();
        $establishment = $this->texts("SELECT id::text FROM establishment WHERE company_id = '$company'")[0];
        [$product, $vendor, $customer] = [$this->ids['ART-LIBRE'], $this->ids['F-LIBRE'], $this->ids['CLI-LIBRE']];
        $this->uploadFile($this->path("products/$product/photos"), 'photo.jpg', self::jpeg(40, 30));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $connection->insert('product_barcode', $this->row(['product_id' => $product, 'role' => 'supplier', 'code' => 'SUD-1', 'match_key' => 'SUD-1', 'quantity' => 1, 'created_at' => $at, 'supplier_id' => $vendor]));
        $connection->insert('product_vendor', $this->row(['product_id' => $product, 'vendor_id' => $vendor, 'created_at' => $at]));
        $connection->insert('product_home_location', $this->row(['product_id' => $product, 'establishment_id' => $establishment, 'location_id' => $this->site(), 'position' => 0, 'created_at' => $at, 'updated_at' => $at]));
        $connection->insert('product_reorder_point', $this->row(['product_id' => $product, 'establishment_id' => $establishment, 'quantity' => '5.000', 'created_at' => $at, 'updated_at' => $at]));
        $connection->insert('product_cost_change', $this->row(['product_id' => $product, 'old_cost' => null, 'new_cost' => '0.300', 'source' => 'edit', 'at' => $at]));
        foreach (['Tous' => null, 'Sfax' => $customer] as $name => $for) {
            $list = $this->row(['name' => $name, 'customer_id' => $for, 'is_active' => 'true', 'created_at' => $at, 'updated_at' => $at]);
            $connection->insert('price_list', $list);
            $connection->insert('price_list_item', $this->row(['price_list_id' => $list['id'], 'product_id' => $product, 'min_quantity' => '1', 'unit_price_net' => '0.400']));
        }
        foreach (['CLI-LIBRE' => 'Leïla', 'CLI-FACTURE' => 'Karim'] as $number => $first) {
            $this->postJson($this->path("customers/{$this->ids[$number]}/contacts"), ['firstName' => $first, 'lastName' => 'Ben Salah', 'email' => null, 'phone' => null, 'role' => null, 'isPrimary' => false]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $owner = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $this->em()->persist(new Setting(SettingAddress::product($owner, Uuid::fromString($product)), 'article.stock_tracking', false, self::heldNow()));
        $this->em()->persist(new Setting(SettingAddress::customer($owner, Uuid::fromString($customer)), 'document.payment_terms_days', 60, self::heldNow()));
        $this->em()->flush();
    }

    /** @return array<string, int> */
    private function previewOf(string $part): array
    {
        $this->getJson($this->path('data-erasure'));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        foreach ($this->arrayAt($this->json(), 'parts') as $counted) {
            self::assertIsArray($counted);
            if ($part === ($counted['part'] ?? null)) {
                /** @var array<string, int> $counts */
                $counts = $counted['counts'] ?? [];

                return $counts;
            }
        }
        self::fail("the page offers no part $part");
    }

    /**
     * @param list<string> $parts
     *
     * @return array<string, mixed>
     */
    private function erased(array $parts): array
    {
        $this->postJson($this->path('data-erasures'), ['parts' => $parts]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->json();
    }

    /** @param array<string, mixed> $erasure */
    private function undone(array $erasure): void
    {
        $this->postJson($this->path('data-erasures/'.$this->stringAt($erasure, 'id').'/undo'), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM data_erasure_row'), 'the copy went');
    }

    private function merged(string $kept, string $away): string
    {
        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $this->ids[$kept], 'ids' => [$this->ids[$away]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->stringAt($this->json(), 'id');
    }

    private function invoice(string $customer, string $product): string
    {
        return $this->made('invoices', ['customerId' => $this->ids[$customer], 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null, 'lines' => [['productId' => $this->ids[$product], 'quantity' => '2']]]);
    }

    private function issued(string $invoice): void
    {
        $this->postJson($this->path("invoices/$invoice/issue"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    private function quote(string $customer, string $product): string
    {
        return $this->made('quotes', ['customerId' => $this->ids[$customer], 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [['productId' => $this->ids[$product], 'quantity' => '3']]]);
    }

    private function deliveryNote(string $customer, string $product): string
    {
        return $this->made('delivery-notes', ['customerId' => $this->ids[$customer], 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->ids[$product], 'quantity' => '1']]]);
    }

    private function order(string $vendor, string $product): string
    {
        return $this->made('purchase-orders', ['vendorId' => $this->ids[$vendor], 'lines' => [['productId' => $this->ids[$product], 'quantity' => '10']]]);
    }

    private function receipt(string $vendor, string $product): string
    {
        return $this->made('stock-movements', ['operation' => 'receive', 'productId' => $this->ids[$product], 'locationId' => $this->site(), 'quantity' => '3', 'vendorId' => $this->ids[$vendor]]);
    }

    private function expense(string $vendor): string
    {
        $category = $this->made('expense-categories', ['name' => 'Achats', 'parentId' => null]);
        $tax = $this->texts("SELECT id::text FROM tax_component WHERE company_id = '{$this->companyId()}' AND code = 'TVA19'")[0];
        $id = $this->made('expenses', ['date' => self::dayOf($this->company), 'reference' => null, 'description' => 'Visserie', 'vendorId' => $this->ids[$vendor], 'categoryId' => $category, 'lines' => [['amountNet' => '10.000', 'taxComponentIds' => [$tax]]], 'notes' => null]);
        $this->postJson($this->path("expenses/$id/record"), null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @param array<string, mixed> $body */
    private function made(string $resource, array $body): string
    {
        $this->postJson($this->path($resource), $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->stringAt($this->json(), 'id');
    }

    private function site(): string
    {
        $this->getJson($this->path('stock-locations'));

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function aCustomer(string $number, string $name): void
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard') ?? self::fail('no standard regime');
        $customer = Customer::create($this->owned(), $number, self::aTunisianBusiness($name), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->ids[$number] = $customer->getId()->toRfc4122();
    }

    private function aProduct(string $reference): void
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId()) ?? self::fail('no unit');
        $product = Product::create($this->owned(), $reference, new ProductDetails($reference, null, ProductKind::Goods, '120'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->ids[$reference] = $product->getId()->toRfc4122();
    }

    private function aVendor(string $number, string $name): void
    {
        $vendor = Vendor::create($this->owned(), $number, new VendorProfile($name), self::heldNow());
        $this->em()->persist($vendor);
        $this->ids[$number] = $vendor->getId()->toRfc4122();
    }

    private function owned(): Company
    {
        return $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
    }

    /** @return list<array{string, bool}> each record left, by its number, and whether it is switched on */
    private function numbersOf(string $table, string $number): array
    {
        return \array_map(static fn (array $row): array => [\is_string($row['number']) ? $row['number'] : self::fail('a number is a text'), true === $row['is_active']], $this->em()->getConnection()->fetchAllAssociative("SELECT $number AS number, is_active FROM $table WHERE company_id = ? ORDER BY $number", [$this->companyId()]));
    }

    /**
     * What a snapshot reads once the erasure switched one of its records off and the undo on again.
     *
     * @param array<string, list<array<string, mixed>>> $rows
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function switchedOffAndOn(array $rows, string $table, string $number): array
    {
        $rows[$table] = \array_map(function (array $row) use ($number): array {
            if ($row['id'] === $this->ids[$number]) {
                self::assertIsInt($row['version']);
                $row['version'] += 2;
            }

            return $row;
        }, $rows[$table]);

        return $rows;
    }

    /** @return array<string, list<array<string, mixed>>> every row of the company in the tables the parts reach, by table */
    private function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = \array_map(static function (string $row): array {
                /** @var array<string, mixed> $columns */
                $columns = json_decode($row, true, flags: \JSON_THROW_ON_ERROR);

                return $columns;
            }, $this->texts("SELECT to_jsonb(t)::text FROM $table t WHERE company_id = '{$this->companyId()}' ORDER BY id"));
        }

        return $rows;
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->companyId().'/'.$resource;
    }

    private function rowsOf(string $sql): int
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsInt($value);

        return $value;
    }

    /** @return list<string> */
    private function texts(string $sql): array
    {
        return \array_map(static fn (mixed $value): string => \is_string($value) ? $value : self::fail('a text was expected'), $this->em()->getConnection()->fetchFirstColumn($sql));
    }
}
