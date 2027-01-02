<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\Domain\Model\AuditLog;
use App\CustomFields\Domain\Model\CustomFieldDefinition;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\CustomFields\Domain\ValueObject\CustomFieldType;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\ProductHomeLocation;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Application\CustomerPrice;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\ProductCheckReason;
use App\Module\Products\Domain\ValueObject\ProductCheckScope;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Products imported from a file, the second subject after customers (docs/SPEC.md § 8 row 59). A product names its
 * unit by the code its company knows it under and its category by name, as a person filling in a spreadsheet would.
 */
final class ProductImportTest extends ApiTestCase
{
    private const string HEADER = 'reference,name,kind,unit_code,category,unit_price_net,cost_price,barcode,default_tax_codes,active,custom.shelf';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $now = self::heldNow();
        $this->em()->persist(ProductCategory::create($this->company, 'Visserie', null, $now));
        $this->em()->persist(CustomFieldDefinition::create($this->company, CustomFieldEntity::Product, 'shelf', 'Rayon', CustomFieldType::Text, false, [], 1, $now));
        $this->em()->flush();
    }

    public function testAPreviewSaysWhatWouldHappenAndStoresNothing(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import($this->twoProducts(), dryRun: true);

        $this->assertImportStands();
        self::assertSame(['committed' => false, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [self::untaxed(3)], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(0, $this->products());
    }

    public function testAnImportCreatesEveryRowUnderTheRulesOfTheProductForm(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import($this->twoProducts());

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [self::untaxed(3)], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $screw = $this->product('VIS-6X40');
        self::assertSame('Vis 6x40 zinguée', $screw->getDetails()->name);
        self::assertSame('goods', $screw->getDetails()->kind->value);
        self::assertSame('H87', $screw->getUnit()->getCode());
        self::assertSame('Visserie', $screw->getCategory()?->getName());
        self::assertSame('0.4500', $screw->getDetails()->unitPriceNet, 'a decimal comma is read as a point');
        self::assertSame('0.2200', $screw->getDetails()->costPrice);
        self::assertSame([['unit', '6191234567897', 1]], self::codes($screw));
        self::assertSame([$this->taxId('TVA19')], $screw->getDefaultTaxComponentIds());
        self::assertSame(['shelf' => 'A12'], $screw->getCustomFields());
        self::assertFalse($screw->isActive());
        $work = $this->product('MO-TOUR');
        self::assertSame('service', $work->getDetails()->kind->value);
        self::assertSame('HUR', $work->getUnit()->getCode());
        self::assertNull($work->getCategory());
        self::assertTrue($work->isActive());
        self::assertSame(2, $this->numberOf("SELECT COUNT(*) FROM audit_log WHERE action = 'product.created'"));
    }

    /**
     * What no row of a file changes (who imports and what they may see, the company's units, categories and taxes) is
     * read once for the file: read again for each row, a file of 2000 rows ran 54,000 queries and took
     * most of the 30 seconds a request is given.
     */
    public function testAFileReadsWhatNoRowChangesOnceNotOncePerRow(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $rows = static fn (int $count): string => self::HEADER.implode('', \array_map(
            static fn (int $at): string => \sprintf("\nREF-%03d,Article %d,goods,H87,Visserie,\"1,000\",\"0,500\",,TVA19,oui,A%d", $at, $at, $at),
            range(1, $count),
        ))."\n";

        $this->import($rows(2), dryRun: true);
        $this->assertImportStands();
        $few = $this->tablesRead();
        $this->import($rows(12), dryRun: true);
        $this->assertImportStands();
        $many = $this->tablesRead();

        // The custom fields are read once by the import; the product form's use case reads their rules again for each
        // product it writes, its own rule and one query.
        $once = ['membership', 'subscription', 'unit', 'product_category', 'tax_component'];
        self::assertSame(
            \array_map(static fn (string $table): int => $few[$table] ?? 0, $once),
            \array_map(static fn (string $table): int => $many[$table] ?? 0, $once),
            'ten rows more read these tables no more often',
        );
    }

    /** Every flush walks every managed entity, so a written row must leave the unit of work (row 59, customers). */
    public function testWhatARowWroteIsNoLongerManagedOnceItIsWritten(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import($this->twoProducts());

        $this->assertImportStands();
        $managed = $this->em()->getUnitOfWork()->getIdentityMap();
        self::assertSame([], $managed[Product::class] ?? [], 'no product a row wrote is still managed');
        self::assertSame([], $managed[AuditLog::class] ?? [], 'no audit row is still managed');
    }

    /** A refusal reaches the person in their language through a stable code and its parameters, whichever rule made it. */
    public function testEveryRejectedRowCarriesACodeAndItsParameters(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(
            "reference,name,kind,unit_code,category,unit_price_net,active\n"
            .",Sans référence,goods,H87,,1.000,\n"
            ."ART-2,Matière,matière,H87,,1.000,\n"
            ."ART-3,Unité,goods,XXX,,1.000,\n"
            ."ART-4,Rayon,goods,H87,Inconnue,1.000,\n"
            ."ART-5,Prix,goods,H87,,-1,\n"
            ."ART-6,Actif,goods,H87,,1.000,peut-être\n"
            ."ART-2,Double,goods,H87,,1.000,\n",
            dryRun: true,
        );

        $this->assertImportStands();
        $rejected = \array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [3, 'kind', 'not_one_of', ['choices' => 'goods, service']],
            [4, 'unit_code', 'unknown_unit', ['code' => 'XXX']],
            [5, 'category', 'unknown_category', ['name' => 'Inconnue']],
            [6, 'unit_price_net', 'invalid_price', []],
            [7, 'active', 'not_yes_or_no', []],
            [8, 'reference', 'duplicate_in_file', ['line' => 3]],
        ], $rejected);
    }

    /**
     * A price as a spreadsheet writes it: thousands set apart, a decimal comma, a float the sheet computed; and the kind
     * in the words the screen shows. Only a price finer than the column holds is refused, saying how fine it may be.
     */
    public function testNumbersAndChoicesAreReadAsSpreadsheetsWriteThem(): void
    {
        $this->em()->persist(CustomFieldDefinition::create($this->company, CustomFieldEntity::Product, 'checked', 'Contrôlé le', CustomFieldType::Date, false, [], 2, self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(
            "reference,name,kind,unit_code,unit_price_net\n"
            ."ART-1,Perceuse,Bien,H87,\"1\u{00A0}234,5\"\n"
            ."ART-2,Pose,Service,H87,14.875000000000002\n"
            ."ART-3,Clou,goods,H87,\"9,12345\"\n",
            dryRun: true,
        );

        $this->assertImportStands();
        self::assertSame([2, 3], $this->arrayAt($this->json(), 'created'));
        self::assertSame([[4, 'unit_price_net', 'too_many_decimals', ['max' => 4]]], $this->rejections());

        $this->import("reference,name,kind,unit_code,unit_price_net,custom.checked\nART-1,Perceuse,Bien,H87,\"1\u{00A0}234,5\",15/03/2026\nART-2,Pose,Service,H87,14.875000000000002,\n");

        $this->assertImportStands();
        self::assertSame(['goods', '1234.5000'], [$this->product('ART-1')->getDetails()->kind->value, $this->product('ART-1')->getDetails()->unitPriceNet]);
        self::assertSame(['service', '14.8750'], [$this->product('ART-2')->getDetails()->kind->value, $this->product('ART-2')->getDetails()->unitPriceNet]);
        self::assertSame('2026-03-15', $this->product('ART-1')->getCustomFields()['checked'] ?? null, 'a day as people here write it');
    }

    /** A file and the form say a text too long the same way, with its maximum. */
    public function testATooLongNameIsRefusedAsTheFormRefusesIt(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net\nART-1,".str_repeat('a', ProductDetails::NAME_MAX + 1).",H87,1.000\n", dryRun: true);

        $this->assertImportStands();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame(['name', 'invalid_text', ['min' => 1, 'max' => ProductDetails::NAME_MAX]], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null, $rejected[0]['params'] ?? null]);
    }

    /** A row without a reference is given the next of the company's format, and told so (docs/SPEC.md § 7, 2026-09-17 (3)). */
    public function testARowWithoutAReferenceIsGivenTheNextOneAndToldWhich(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $file = "name,unit_code,unit_price_net,barcode\nCheville 8,H87,0.1,6191234567880\nCheville 10,H87,0.12,\n";

        $this->import($file, dryRun: true);
        $this->assertImportStands();
        $given = [
            ['line' => 2, 'column' => 'reference', 'code' => 'reference_given', 'params' => ['reference' => 'ART-00001']],
            self::untaxed(2),
            ['line' => 3, 'column' => 'reference', 'code' => 'reference_given', 'params' => ['reference' => 'ART-00002']],
            self::untaxed(3),
        ];
        self::assertSame(['committed' => false, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => $given, 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(0, $this->products());

        $this->import($file);
        self::assertSame(['committed' => true, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => $given, 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame('Cheville 8', $this->product('ART-00001')->getDetails()->name);
        self::assertSame([['unit', '6191234567880', 1]], self::codes($this->product('ART-00001')));
        self::assertSame('Cheville 10', $this->product('ART-00002')->getDetails()->name);
    }

    /**
     * A new product the row names no tax for is created without any, as the file says, and the preview points it out:
     * every document would then sell it without VAT. A product already held keeps its taxes and is not pointed out.
     */
    public function testANewProductWithoutTaxesIsCreatedSoAndPointedOut(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $file = "reference,name,unit_code,unit_price_net,default_tax_codes\nVIS-1,Vis 1,H87,1,\nVIS-2,Vis 2,H87,1,TVA19\n";

        $this->import($file, dryRun: true);
        $this->assertImportStands();
        $untaxed = [self::untaxed(2)];
        self::assertSame($untaxed, $this->json()['notes']);

        $this->import($file);
        self::assertSame([[2, 3], $untaxed], [$this->json()['created'], $this->json()['notes']]);
        self::assertSame([], $this->product('VIS-1')->getDefaultTaxComponentIds());

        $this->import("reference,name\nVIS-1,Vis une\n", mode: 'upsert');
        self::assertSame([[2], []], [$this->json()['updated'], $this->json()['notes']]);
    }

    /** Without a reference, a row is found again by the unit code written in it, and only by that. */
    public function testARowWithoutAReferenceIsFoundAgainByItsUnitCode(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->import("name,unit_code,unit_price_net,barcode\nCheville 8,H87,0.1,6191234567880\n");
        $this->assertImportStands();
        $again = "name,unit_price_net,barcode\nCheville 8 mm,0.15,6191234567880\n";

        $this->import($again, dryRun: true);
        self::assertSame([[2, 'barcode', 'already_exists', ['reference' => 'ART-00001']]], $this->rejections());

        $this->import($again, mode: 'upsert');
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'name', 'before' => 'Cheville 8', 'after' => 'Cheville 8 mm'], ['line' => 2, 'column' => 'unit_price_net', 'before' => '0.1000', 'after' => '0.1500']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $this->em()->clear();
        $updated = $this->product('ART-00001');
        self::assertSame(['Cheville 8 mm', '0.1500'], [$updated->getDetails()->name, $updated->getDetails()->unitPriceNet]);
        self::assertSame(1, $this->products(), 'found again, not made twice');
    }

    /** Quantities only for someone who writes stock, while the company keeps it. */
    public function testTheQuantitiesAreOfferedOnlyToWhoeverWritesStockWhileItIsKept(): void
    {
        $this->signedIn(['product.read', 'product.write', 'stock.write']);
        self::assertSame(['stock_add', 'stock_count', 'location', 'ignore_quantities', 'recount'], array_values(array_intersect($this->guide(), ['stock_add', 'stock_count', 'location', 'ignore_quantities', 'recount'])));

        $this->em()->persist(ModuleState::of($this->em()->find(Company::class, $this->company->getId()) ?? self::fail('The company is gone.'), 'inventory', false, self::heldNow()));
        $this->em()->flush();
        self::assertSame([], array_values(array_intersect($this->guide(), ['stock_add', 'stock_count', 'location', 'ignore_quantities', 'recount'])), 'the stock switched off');
    }

    public function testSomebodyWhoCannotWriteStockIsRefusedTheQuantityColumns(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net,stock_count\nVIS-6X40,Vis,H87,1,5\n", dryRun: true);

        $this->assertImportStopped();
        self::assertSame(['stock_count'], $this->json()['columns'] ?? null);
    }

    public function testANewProductIsCountedWhereItCanOnlyBeAndAKnownOneGetsGoodsAtItsCost(): void
    {
        $this->stockKept();
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.write']);

        $this->import("reference,name,unit_code,unit_price_net,cost_price,stock_add,stock_count,location\nVIS-6X40,Vis,H87,1,0.2,,120,\nVIS-8X60,Vis 8,H87,2,0.3,,7,Z1\n");

        $this->assertImportStands();
        self::assertSame([
            self::untaxed(2),
            ['line' => 2, 'column' => 'stock_count', 'code' => 'stock_change', 'params' => ['location' => '000', 'before' => '0', 'after' => '120']],
            self::untaxed(3),
            ['line' => 3, 'column' => 'stock_count', 'code' => 'stock_change', 'params' => ['location' => 'Z1', 'before' => '0', 'after' => '7']],
        ], $this->json()['notes'] ?? null);
        self::assertSame(['120.000', '7.000'], [$this->onHand('VIS-6X40', '000'), $this->onHand('VIS-8X60', 'Z1')]);

        $this->import("reference,name,cost_price,stock_add\nVIS-6X40,Vis,0.25,24\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame('144.000', $this->onHand('VIS-6X40', '000'));
        self::assertSame('0.2500', $this->em()->getConnection()->fetchOne("SELECT unit_cost FROM stock_movement WHERE source_type = 'receipt'"), 'at the cost the row gives');
        self::assertSame(3, $this->numberOf('SELECT COUNT(*) FROM stock_movement WHERE import_run_id IS NOT NULL'), 'two counts and a receipt, each the import’s');
    }

    public function testARowAddsOrCountsAndAFileMayBeReadForItsPricesAlone(): void
    {
        $this->stockKept();
        $this->signedIn(['product.read', 'product.write', 'stock.write']);
        $file = "reference,name,unit_code,unit_price_net,stock_add,stock_count\nVIS-6X40,Vis,H87,1,5,5\nSRV-1,Pose,H87,1,,1\n";
        $this->import($file, dryRun: true);
        self::assertSame([[2, 'stock_count', 'stock_add_and_count', []]], $this->rejections());

        $this->import($file, dryRun: true, switches: ['ignore_quantities']);

        $this->assertImportStands();
        self::assertSame([[2, 3], [], [self::untaxed(2), self::untaxed(3)]], [$this->json()['created'] ?? null, $this->json()['rejected'] ?? null, $this->json()['notes'] ?? null], 'no quantity read, so none refused and no stock noted');
    }

    public function testAServiceTakesNoQuantity(): void
    {
        $this->stockKept();
        $this->signedIn(['product.read', 'product.write', 'stock.write']);

        $this->import("reference,name,kind,unit_code,unit_price_net,stock_count\nSRV-1,Pose,service,H87,1,1\n", dryRun: true);

        self::assertSame([[2, 'stock_count', 'not_stocked', ['reference' => 'SRV-1']]], $this->rejections());
    }

    public function testACountAfterGoodsMovedWaitsForRecompter(): void
    {
        $this->stockKept();
        $this->signedIn(['product.read', 'product.write', 'stock.write']);
        $this->import("reference,name,unit_code,unit_price_net,stock_count\nVIS-6X40,Vis,H87,1,10\n");
        $this->import("reference,name,stock_add\nVIS-6X40,Vis,5\n", mode: 'upsert');
        self::assertSame('15.000', $this->onHand('VIS-6X40', '000'));

        $this->import("reference,name,stock_count\nVIS-6X40,Vis,12\n", mode: 'upsert', dryRun: true);
        self::assertSame([[2, 'stock_count', 'moved_since_count', ['location' => '000']]], $this->rejections());

        $this->import("reference,name,stock_count\nVIS-6X40,Vis,12\n", mode: 'upsert', switches: ['recount']);
        $this->assertImportStands();
        self::assertSame('12.000', $this->onHand('VIS-6X40', '000'));
    }

    /**
     * Rows found by their codes, several in one file: the code a row is found by is read for its product alone, and left
     * in the unit of work it would point at the product the row detaches, so the second row's flush would die.
     */
    public function testSeveralRowsFoundByTheirCodesAllUpdate(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->import('name,unit_code,unit_price_net,barcode
Cheville 8,H87,0.1,6191234567880
Cheville 10,H87,0.2,6191234567897
');
        $this->assertImportStands();

        $this->import('name,barcode
Cheville 8 mm,6191234567880
Cheville 10 mm,6191234567897
', mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2, 3]], [$this->json()['created'] ?? null, $this->json()['updated'] ?? null]);
    }

    /** A new product whose name another already holds is pointed out, whatever it is named by. */
    public function testANewProductWithItsOwnReferenceButAHeldNameIsPointedOut(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();

        $this->import("reference,name,unit_code,unit_price_net\nVIS-NEUVE,Vis 6x40 zinguée,H87,0.5\n", dryRun: true);

        self::assertSame([['line' => 2, 'column' => 'name', 'code' => 'name_held', 'params' => ['reference' => 'VIS-6X40']], self::untaxed(2)], $this->json()['notes'] ?? null);
    }

    /** A row with neither a reference nor a code cannot be found again, so a name already held is pointed out. */
    public function testARowWithNeitherReferenceNorCodeWhoseNameIsHeldIsPointedOut(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();

        $this->import("name,unit_code,unit_price_net\nvis 6X40 zinguée,H87,0.5\nÉcrou M6,H87,0.2\n", mode: 'upsert', dryRun: true);

        self::assertSame(['committed' => false, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [
            ['line' => 2, 'column' => 'name', 'code' => 'name_shared', 'params' => ['reference' => 'VIS-6X40']],
            ['line' => 2, 'column' => 'reference', 'code' => 'reference_given', 'params' => ['reference' => 'ART-00001']],
            self::untaxed(2),
            ['line' => 3, 'column' => 'reference', 'code' => 'reference_given', 'params' => ['reference' => 'ART-00002']],
            self::untaxed(3),
        ], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
    }

    /**
     * A refusal says its own reason and names the cell at fault, rather than a reason guessed from the field it was
     * about: a code another product holds is that product's, not a row to re-run in the other mode.
     */
    public function testARefusalCarriesItsOwnReasonAndNamesTheCellAtFault(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $long = str_repeat('a', 2001);

        $this->import("reference,name,unit_code,unit_price_net,barcode,custom.shelf\nART-7,Clou,H87,0.1,6191234567897,\nART-8,Clou 2,H87,0.1,,$long\n", dryRun: true);

        self::assertSame([
            [2, 'barcode', 'barcode_taken', ['reference' => 'VIS-6X40']],
            [3, 'custom.shelf', 'invalid_text', ['max' => 2000]],
        ], $this->rejections());
    }

    /** @return list<array{mixed, mixed, mixed, mixed}> */
    private function rejections(): array
    {
        return array_values(\array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [null, null, null, null],
            $this->arrayAt($this->json(), 'rejected'),
        ));
    }

    /**
     * A new product the row gives no unit is sold in the company's default one and asks for it to be confirmed, which a
     * later row naming its unit does; goods from a file await their count. A row found again without a unit confirms none.
     */
    public function testARowWithoutAUnitTakesTheDefaultUnitToConfirmAndNewGoodsAwaitTheirCount(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,kind,unit_price_net\nART-9,Sans unité,goods,1.000\nSRV-9,Pose,service,5.000\n");
        $this->assertImportStands();
        self::assertSame([[2, 3], []], [$this->json()['created'] ?? null, $this->json()['rejected'] ?? null]);
        self::assertContains(['line' => 2, 'column' => 'unit_code', 'code' => 'unit_to_confirm', 'params' => ['code' => 'C62']], $this->arrayAt($this->json(), 'notes'));
        $goods = $this->productOf('ART-9');
        self::assertSame(['C62', true, true], [$goods->getUnit()->getCode(), \in_array(ProductCheckReason::UnitToConfirm, $goods->checkReasons(self::everything()), true), $goods->awaitsCount()]);
        self::assertFalse($this->productOf('SRV-9')->awaitsCount(), 'a service is never counted');

        $this->import("reference,name\nART-9,Sans unité encore\n", mode: 'upsert');
        self::assertContains(ProductCheckReason::UnitToConfirm, $this->productOf('ART-9')->checkReasons(self::everything()), 'a row that names no unit confirms none');

        $this->import("reference,name,unit_code\nART-9,Sans unité encore,H87\n", mode: 'upsert');
        self::assertSame([[2], []], [$this->json()['updated'] ?? null, $this->json()['rejected'] ?? null], json_encode($this->json(), \JSON_THROW_ON_ERROR));
        $confirmed = $this->productOf('ART-9');
        self::assertSame(['H87', false, true], [$confirmed->getUnit()->getCode(), \in_array(ProductCheckReason::UnitToConfirm, $confirmed->checkReasons(self::everything()), true), $confirmed->awaitsCount()]);
    }

    /** A product the file gives no unit is sold in its category's default one, as the form proposes, else in the company's. */
    public function testAProductWithoutAUnitTakesItsCategorysDefaultOne(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $now = self::heldNow();
        $category = ProductCategory::create($company, 'Vrac', null, $now);
        $this->em()->persist($category);
        $this->em()->persist(new Setting(SettingAddress::productCategory($company, $category->getId()), 'article.default_unit', 'KGM', $now));
        $this->em()->flush();

        $this->import("reference,name,unit_price_net,category\nART-1,Sable,1,Vrac\nART-2,Vis,1,\n");

        $this->assertImportStands();
        self::assertSame(['KGM', 'C62'], [$this->productOf('ART-1')->getUnit()->getCode(), $this->productOf('ART-2')->getUnit()->getCode()]);
        self::assertContains(ProductCheckReason::UnitToConfirm, $this->productOf('ART-1')->checkReasons(self::everything()), 'a unit the file does not name is still to confirm');
    }

    /** A note in « to_check » marks the product with it; a blank cell keeps the mark; a note past its maximum is the cell's refusal. */
    public function testTheToCheckColumnMarksAProductWithItsNoteAndABlankCellKeepsIt(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,to_check\nART-2,Écrou,H87,1,".str_repeat('a', CheckMark::NOTE_MAX + 1)."\n", dryRun: true);
        self::assertSame([[2, 'to_check', 'invalid_text', ['max' => CheckMark::NOTE_MAX]]], $this->rejections());
        $this->import("reference,name,unit_code,unit_price_net,to_check\nART-1,Vis,H87,1,prix fournisseur à relire\n");
        $this->assertImportStands();
        self::assertEquals(new CheckMark(true, 'prix fournisseur à relire'), $this->productOf('ART-1')->getCheckMark());

        $this->import("reference,name,to_check\nART-1,Vis zinguée,\n", mode: 'upsert');
        self::assertEquals(new CheckMark(true, 'prix fournisseur à relire'), $this->productOf('ART-1')->getCheckMark(), 'a blank cell keeps the mark');
        $this->import("reference,name,to_check\nART-1,Vis zinguée,prix fournisseur à relire\n", mode: 'upsert');
        self::assertSame([[], [2]], [$this->json()['updated'] ?? null, $this->json()['unchanged'] ?? null], 'the same note is no change');
    }

    public function testCreateModeRefusesAKnownReferenceAndUpsertFillsInOnlyTheCellsTheRowHas(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $second = "reference,name,unit_price_net\nVIS-6X40,Vis 6x40 inox,\n";

        $this->import($second, dryRun: true);
        $refused = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($refused[0] ?? null);
        self::assertSame('already_exists', $refused[0]['code'] ?? null);

        $this->import($second, mode: 'upsert');

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'name', 'before' => 'Vis 6x40 zinguée', 'after' => 'Vis 6x40 inox']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $this->em()->clear();
        $updated = $this->product('VIS-6X40');
        self::assertSame('Vis 6x40 inox', $updated->getDetails()->name);
        self::assertSame('0.4500', $updated->getDetails()->unitPriceNet, 'a blank cell keeps what is there');
        self::assertSame('Visserie', $updated->getCategory()?->getName(), 'a column the file lacks keeps what is there');
        self::assertSame(['shelf' => 'A12'], $updated->getCustomFields());
        self::assertSame([['unit', '6191234567897', 1]], self::codes($updated));
    }

    /**
     * A cell pasted from a web page or another program carries no-break, narrow no-break or zero-width spaces at its
     * ends, which no person sees: a reference so written is the product already there, never a second one beside it,
     * and a name keeps none of them.
     */
    public function testACellsInvisibleSpacesAtItsEndsAreNotPartOfIt(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $before = $this->products();

        $this->import("reference,name\n\u{00A0}VIS-6X40\u{202F},\u{200B}Vis 6x40 inox\u{00A0}\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2]], [$this->importReport()['created'], $this->importReport()['updated']]);
        self::assertSame($before, $this->products());
        $this->em()->clear();
        self::assertSame('Vis 6x40 inox', $this->product('VIS-6X40')->getDetails()->name);
    }

    /**
     * What the product holds that no column of the file writes is kept by an upsert, as a blank cell keeps what it
     * names: a file that does not mention substitution groups does not take a product out of its group.
     */
    public function testAnUpsertKeepsTheSubstitutionGroupNoColumnWrites(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $screw = $this->product('VIS-6X40');
        $held = $screw->getDetails();
        $screw->revise($screw->getReference(), new ProductDetails($held->name, $held->description, $held->kind, $held->unitPriceNet, $held->costPrice, 'Vis de 6'), $screw->getUnit(), $screw->getCategory(), \array_map(\Symfony\Component\Uid\Uuid::fromString(...), $screw->getDefaultTaxComponentIds()), $screw->isActive(), self::heldNow());
        $this->em()->flush();
        $this->em()->clear();

        $this->import("reference,name\nVIS-6X40,Vis 6x40 zinguée\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2]], [$this->json()['updated'], $this->json()['unchanged']]);
        $this->em()->clear();
        self::assertSame('Vis de 6', $this->product('VIS-6X40')->getDetails()->substitutionGroup);
    }

    /**
     * A file names a product's substitution group and how its stock is told apart, as the product form does, the
     * tracking in its code or as the screen says it; a blank cell keeps what the product has (F26).
     */
    public function testAFileNamesTheSubstitutionGroupAndTheTracking(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net,substitution_group,tracking\nVIS-1,Vis 1,H87,1,Vis de 6,lot\nVIS-2,Vis 2,H87,1,,Par numéro de série\nVIS-3,Vis 3,H87,1,,\n");

        $this->assertImportStands();
        self::assertSame([2, 3, 4], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        $of = fn (string $reference): array => [$this->product($reference)->getDetails()->substitutionGroup, $this->product($reference)->getTracking()];
        self::assertSame([['Vis de 6', ProductTracking::Lot], [null, ProductTracking::Serial], [null, ProductTracking::None]], [$of('VIS-1'), $of('VIS-2'), $of('VIS-3')]);

        $this->import("reference,name,substitution_group,tracking\nVIS-1,Vis 1,,\nVIS-2,Vis 2,Vis de 6,\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[3], [2]], [$this->json()['updated'], $this->json()['unchanged']], 'a blank cell keeps what is set');
        self::assertSame([['line' => 3, 'column' => 'substitution_group', 'before' => '', 'after' => 'Vis de 6']], $this->json()['changes']);
        $this->em()->clear();
        self::assertSame([['Vis de 6', ProductTracking::Lot], ['Vis de 6', ProductTracking::Serial]], [$of('VIS-1'), $of('VIS-2')]);
    }

    /** @return iterable<string, array{string, string, string, string, array<string, int|string>}> */
    public static function refusedSheetCells(): iterable
    {
        yield 'a tracking that is none of the three' => ['goods', 'tracking', 'souvent', 'not_one_of', ['choices' => 'none, lot, serial']];
        yield 'a service tracked by lot' => ['service', 'tracking', 'lot', 'service_untracked', []];
        yield 'a group past its length' => ['goods', 'substitution_group', str_repeat('g', 81), 'invalid_text', ['max' => 80]];
    }

    /**
     * Each cell is held to what the product form holds it to, and the row is refused naming the column.
     *
     * @param array<string, int|string> $params
     */
    #[DataProvider('refusedSheetCells')]
    public function testASheetCellTheFormWouldRefuseIsRefusedOnItsColumn(string $kind, string $column, string $cell, string $code, array $params): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,kind,unit_code,unit_price_net,$column\nVIS-1,Vis 1,$kind,H87,1,$cell\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2, $column, $code, $params]], $this->rejections());
    }

    /** Once stock moved, the tracking is the one it moved under: a file asking for another is refused on its cell. */
    public function testATrackingStockAlreadyMovedUnderIsKept(): void
    {
        $this->stockKept();
        $this->signedIn(['product.read', 'product.write', 'stock.write']);
        $this->import("reference,name,unit_code,unit_price_net,stock_add\nVIS-1,Vis 1,H87,1,5\n");
        $this->assertImportStands();

        $this->import("reference,name,tracking\nVIS-1,Vis 1,lot\n", mode: 'upsert', dryRun: true);

        self::assertSame([[2, 'tracking', 'tracking_kept_by_stock', []]], $this->rejections());
    }

    /**
     * A shop's sheet holds its prices taxes included (F26): the net price kept is one at which a unit comes to exactly
     * that figure, counted forward over the row's taxes, else the product's, a FODEC entering the VAT base included.
     */
    public function testAPriceTaxesIncludedIsKeptAsTheNetPriceThatComesToIt(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_gross,default_tax_codes\nVIS-1,Vis 1,H87,\"1,190\",TVA19\nVIS-2,Vis 2,H87,12.019,FODEC TVA19\nVIS-3,Vis 3,H87,10,TVA19\nVIS-4,Vis 4,H87,5,\n");

        $this->assertImportStands();
        self::assertSame([2, 3, 4, 5], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        $net = fn (string $reference): string => $this->product($reference)->getDetails()->unitPriceNet;
        self::assertSame(['1.0000', '10.0000', '8.4034', '5.0000'], [$net('VIS-1'), $net('VIS-2'), $net('VIS-3'), $net('VIS-4')]);
        $prices = static::getContainer()->get(CustomerPrice::class);
        self::assertSame(['1.190', '12.019', '10.000', '5.000'], \array_map(fn (string $reference): string => $prices->of($this->product($reference), 1), ['VIS-1', 'VIS-2', 'VIS-3', 'VIS-4']));
        self::assertSame('120.001', $prices->of($this->product('VIS-3'), 12), 'a dozen at the net price nearest the exact quotient');

        // A product the row names no tax for is counted over its own; the change is its net price, the one it keeps.
        $this->import("reference,name,unit_price_gross\nVIS-3,Vis 3,\"11,900\"\nVIS-1,Vis 1,1.19\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[2], [3]], [$this->json()['updated'], $this->json()['unchanged']]);
        self::assertSame([['line' => 2, 'column' => 'unit_price_net', 'before' => '8.4034', 'after' => '10.0000']], $this->json()['changes']);
        $this->em()->clear();
        self::assertSame('10.0000', $net('VIS-3'));
    }

    /**
     * A price taxes included is refused on its own cell: beside a net price, which could disagree with it; past the
     * currency's decimals; not a price; or a figure no net price comes to, named with the nearest two. Taxes the row
     * names wrongly leave it unjudged, refused on their own cell.
     */
    public function testAPriceTaxesIncludedIsRefusedOnItsCell(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net,unit_price_gross,default_tax_codes\nVIS-1,Vis 1,H87,,9.999,TVA19\nVIS-2,Vis 2,H87,1,1.19,TVA19\nVIS-3,Vis 3,H87,,1.1901,TVA19\nVIS-4,Vis 4,H87,,cher,TVA19\nVIS-5,Vis 5,H87,,-1,TVA19\nVIS-6,Vis 6,H87,,9.999,NOPE\nVIS-7,Vis 7,H87,,9.999,TIMBRE\n", dryRun: true, choices: ['unreachable_gross' => 'refuse']);

        $this->assertImportStands();
        $rejections = $this->rejections();
        self::assertSame([
            [2, 'unit_price_gross', 'gross_unreachable'],
            [3, 'unit_price_gross', 'price_net_and_gross'],
            [4, 'unit_price_gross', 'too_many_decimals'],
            [5, 'unit_price_gross', 'invalid_price'],
            [6, 'unit_price_gross', 'invalid_price'],
            [7, 'default_tax_codes', 'unknown_tax_code'],
            [8, 'default_tax_codes', 'tax_on_document'],
        ], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $rejections));
        self::assertSame([['gross' => '9.999', 'below' => '9.998', 'above' => '10.000'], ['max' => 3]], [$rejections[0][3], $rejections[2][3]]);
    }

    /**
     * A shop's purchases often give their cost as the vendor invoiced it, VAT included: the cost kept is that figure
     * less the VAT at the product's rate, the VAT a liable company gets back, while a FODEC it paid stays in it. A
     * company under the « forfaitaire » regime gets no VAT back, so its cost is the figure as it stands.
     */
    public function testACostTaxesIncludedIsKeptLessTheVatTheCompanyGetsBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,cost_price_gross,default_tax_codes\nVIS-1,Vis 1,H87,2,1.19,TVA19\nVIS-2,Vis 2,H87,2,\"1,212\",FODEC TVA19\nVIS-3,Vis 3,H87,2,1.07,TVA7\n");

        $this->assertImportStands();
        self::assertSame([2, 3, 4], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        $cost = fn (string $reference): ?string => $this->product($reference)->getDetails()->costPrice;
        self::assertSame(['1.0000', '1.0185', '1.0000'], [$cost('VIS-1'), $cost('VIS-2'), $cost('VIS-3')]);

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $company->reviseProfile(new CompanyProfile(vatRegime: 'forfaitaire'), self::heldNow());
        $this->em()->flush();
        $this->import("reference,name,unit_code,unit_price_net,cost_price_gross,default_tax_codes\nVIS-4,Vis 4,H87,2,1.19,TVA19\n");

        self::assertSame([2], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        self::assertSame('1.1900', $cost('VIS-4'), 'no VAT to get back under the forfaitaire regime');
    }

    /**
     * A company under the « forfaitaire » regime charges no VAT, so the price a shop wrote taxes included is the price it
     * charges: nothing is taken off it for a VAT its invoices drop, and the shelf price says the same figure. Taking the
     * VAT off sold every product about 16 % under its label.
     */
    public function testAForfaitaireCompanysPriceTaxesIncludedIsThePriceItCharges(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $company->reviseProfile(new CompanyProfile(vatRegime: 'forfaitaire'), self::heldNow());
        $this->em()->flush();

        $this->import("reference,name,unit_code,unit_price_gross,default_tax_codes\nTE-1,Té 50,H87,14.244,TVA19\n");

        self::assertSame([2], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        self::assertSame('14.2440', $this->product('TE-1')->getDetails()->unitPriceNet);
        self::assertSame('14.244', static::getContainer()->get(CustomerPrice::class)->of($this->product('TE-1'), 1));
    }

    /**
     * A cost taxes included is refused on its own cell beside a cost without them, which could disagree, and where no
     * VAT rate says what to take off it: the row and the product naming none.
     */
    public function testACostTaxesIncludedIsRefusedOnItsCell(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,cost_price,cost_price_gross,default_tax_codes\nVIS-1,Vis 1,H87,2,1,1.19,TVA19\nVIS-2,Vis 2,H87,2,,1.19,\nVIS-3,Vis 3,H87,2,,cher,TVA19\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([
            [2, 'cost_price_gross', 'cost_net_and_gross'],
            [3, 'cost_price_gross', 'cost_gross_without_vat'],
            [4, 'cost_price_gross', 'invalid_price'],
        ], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $this->rejections()));
    }

    /**
     * Ticked, « Donner les taxes par défaut » gives a new product the row names no tax for the taxes the company marks
     * as its default on a line, as the product form does (TVA19, never the stamp), and says so; a product already held
     * keeps its own, none at all for an exempt good. A cost taxes included is then counted over them.
     */
    public function testTheDefaultTaxesSwitchGivesANewUntaxedProductTheCompanysLineDefaults(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import("reference,name,unit_code,unit_price_net\nVIS-0,Vis 0,H87,2\n");
        self::assertSame([2], $this->json()['created']);

        $this->import("reference,name,unit_code,unit_price_net,cost_price_gross\nVIS-1,Vis 1,H87,2,1.19\nVIS-0,Vis zéro,H87,2,\n", mode: 'upsert', switches: ['default_taxes']);

        $this->assertImportStands();
        self::assertSame([[2], [3]], [$this->json()['created'], $this->json()['updated']], json_encode($this->json()['rejected']) ?: '');
        self::assertSame([['line' => 2, 'column' => 'default_tax_codes', 'code' => 'default_taxes_given', 'params' => ['codes' => 'TVA19']]], $this->json()['notes']);
        $this->em()->clear();
        self::assertSame([$this->taxId('TVA19')], $this->product('VIS-1')->getDefaultTaxComponentIds());
        self::assertSame('1.0000', $this->product('VIS-1')->getDetails()->costPrice);
        self::assertSame([], $this->product('VIS-0')->getDefaultTaxComponentIds(), 'a product held keeps its taxes, none included');
    }

    /**
     * A catalogue may know a product before its sale price. Ticked, « Importer désactivés les produits sans prix » creates
     * such a new product at 0 and switched off, which no document sells, still counted in stock, and says so; unticked,
     * or where the row asks it active, a new product without a price is refused as before.
     */
    public function testAnUnpricedProductIsCreatedSwitchedOffOnlyWhenAsked(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $file = "reference,name,unit_code,default_tax_codes,active\nVIS-1,Vis 1,H87,TVA19,\nVIS-2,Vis 2,H87,TVA19,oui\n";

        $this->import($file, dryRun: true);
        self::assertSame([[2, 'unit_price_net', 'value_required'], [3, 'unit_price_net', 'value_required']], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $this->rejections()));

        $this->import($file, dryRun: true, switches: ['unpriced_inactive']);
        self::assertSame([[3, 'unit_price_net', 'value_required']], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $this->rejections()), 'a row asking it active is not switched off behind its back');

        $this->import("reference,name,unit_code,default_tax_codes\nVIS-1,Vis 1,H87,TVA19\n", switches: ['unpriced_inactive']);

        $this->assertImportStands();
        self::assertSame([[2], [['line' => 2, 'column' => 'unit_price_net', 'code' => 'price_to_enter', 'params' => []]]], [$this->json()['created'], $this->json()['notes']]);
        $this->em()->clear();
        self::assertSame(['0.0000', false], [$this->product('VIS-1')->getDetails()->unitPriceNet, $this->product('VIS-1')->isActive()]);
    }

    /** A product sold under what it costs is most often a slip in the sheet: it is created and pointed out. */
    public function testAPriceUnderTheCostIsPointedOut(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,cost_price,default_tax_codes\nVIS-1,Vis 1,H87,0.9,1,TVA19\nVIS-2,Vis 2,H87,1,1,TVA19\n");

        self::assertSame([2, 3], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        self::assertSame([['line' => 2, 'column' => 'unit_price_net', 'code' => 'below_cost', 'params' => ['cost' => '1.0000']]], $this->json()['notes']);
    }

    /**
     * Where the company says so (« Paramètres », import.products_unpriced_inactive), the switch creating an unpriced
     * product switched off starts ticked on the screen; a request names the ticks it wants, so one naming none still
     * creates nothing unpriced.
     */
    public function testTheCompanyMayHaveTheUnpricedSwitchStartTicked(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        self::assertSame([false, null], $this->switchDefault('unpriced_inactive'), 'unticked, as before');

        $this->companySetting('import.products_unpriced_inactive', true);

        self::assertSame([true, null], $this->switchDefault('unpriced_inactive'));
        $this->import("reference,name,unit_code,default_tax_codes\nVIS-1,Vis 1,H87,TVA19\n", dryRun: true);
        self::assertSame([[2, 'unit_price_net', 'value_required']], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $this->rejections()));
    }

    /** A price under the cost is pointed out by default; a file may ask it refused, said only to whoever reads costs. */
    public function testAPriceUnderTheCostMayBeRefusedForWhoeverReadsCosts(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        self::assertSame([false, 'note'], $this->switchDefault('below_cost'));
        $file = "reference,name,unit_code,unit_price_net,cost_price,default_tax_codes\nVIS-1,Vis 1,H87,0.9,1,TVA19\n";

        $this->import($file, dryRun: true, choices: ['below_cost' => 'refuse']);

        self::assertSame([[2, 'unit_price_net', 'below_cost', ['cost' => '1.0000']]], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 4), $this->rejections()));

        // Someone who may not read costs is told nothing of one, so a price they write is never refused for it.
        $this->import("reference,name,unit_code,unit_price_net,cost_price,default_tax_codes\nVIS-1,Vis 1,H87,1,1,TVA19\n");
        $this->assertImportStands();
        $this->company = $this->found();
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['product.read', 'product.write'], 'writer');
        $this->login('writer@twes.local', 'password-1234');
        $this->import("reference,name,unit_price_net\nVIS-1,Vis 1,0.5\n", mode: 'upsert', choices: ['below_cost' => 'refuse']);
        self::assertSame([[], []], [$this->json()['rejected'], $this->json()['notes']]);
        self::assertSame([2], $this->json()['updated'], 'the row kept, its price under a cost nobody here may read');
    }

    /** A price finer than four decimals is refused by default; a file may ask it rounded, each rounding said. */
    public function testAPriceFinerThanItsDecimalsMayBeRoundedAndSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        self::assertSame([false, 'refuse'], $this->switchDefault('excess_decimals'));
        $file = "reference,name,unit_code,unit_price_net,cost_price,default_tax_codes\nVIS-1,Vis 1,H87,\"1,23456\",0.12345,TVA19\n";

        $this->import($file, dryRun: true);
        self::assertSame([[2, 'unit_price_net', 'too_many_decimals'], [2, 'cost_price', 'too_many_decimals']], \array_map(static fn (array $rejection): array => \array_slice($rejection, 0, 3), $this->rejections()));

        $this->import($file, choices: ['excess_decimals' => 'round']);

        $this->assertImportStands();
        self::assertSame([
            ['line' => 2, 'column' => 'unit_price_net', 'code' => 'decimals_rounded', 'params' => ['written' => '1.23456', 'kept' => '1.2346']],
            ['line' => 2, 'column' => 'cost_price', 'code' => 'decimals_rounded', 'params' => ['written' => '0.12345', 'kept' => '0.1235']],
        ], array_values(array_filter($this->arrayAt($this->json(), 'notes'), static fn (mixed $note): bool => \is_array($note) && 'decimals_rounded' === ($note['code'] ?? null))));
        $this->em()->clear();
        self::assertSame(['1.2346', '0.1235'], [$this->product('VIS-1')->getDetails()->unitPriceNet, $this->product('VIS-1')->getDetails()->costPrice]);
    }

    /** In euros the cent is the last digit: 9.99 at 20 % is no net price's, as 8.32 makes 9.98 and 8.33 makes 10.00. */
    public function testInEurosAPriceTaxesIncludedIsCountedToTheCent(): void
    {
        $this->company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_gross,default_tax_codes\nA-1,Pièce 1,H87,\"12,00\",TVA20\nA-2,Pièce 2,H87,9.99,TVA20\nA-3,Pièce 3,H87,9.999,TVA20\n", dryRun: true, choices: ['unreachable_gross' => 'refuse']);

        $this->assertImportStands();
        self::assertSame([
            [3, 'unit_price_gross', 'gross_unreachable', ['gross' => '9.99', 'below' => '9.98', 'above' => '10.00']],
            [4, 'unit_price_gross', 'too_many_decimals', ['max' => 2]],
        ], $this->rejections());
    }

    /**
     * A price taxes included that no net price reaches is taken at the nearest under it unless the person chose the
     * nearest over it, or the row refused: « Prix TTC impossible à atteindre ». Taken, the row says which price it came
     * to; a choice the switch does not offer is no request of this file.
     */
    public function testAPriceTaxesIncludedNoNetReachesIsTakenAsTheChoiceSays(): void
    {
        $this->company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->signedIn(['product.read', 'product.write']);
        $file = "reference,name,unit_code,unit_price_gross,default_tax_codes\nA-2,Pièce 2,H87,9.99,TVA20\n";

        $this->client->request('GET', $this->companyPath().'/imports/products', server: ['HTTP_ACCEPT' => 'application/json']);
        $offered = array_values(array_filter($this->arrayAt($this->json(), 'switches'), static fn (mixed $switch): bool => \is_array($switch) && 'unreachable_gross' === ($switch['key'] ?? null)));
        self::assertSame([[
            'key' => 'unreachable_gross',
            'labelKey' => 'import.products.unreachable_gross',
            'noteKey' => 'import.products.unreachable_gross_note',
            'choices' => [
                ['key' => 'below', 'labelKey' => 'import.products.unreachable_gross_below'],
                ['key' => 'above', 'labelKey' => 'import.products.unreachable_gross_above'],
                ['key' => 'refuse', 'labelKey' => 'import.products.unreachable_gross_refuse'],
            ],
            'ticked' => false,
            'answer' => 'below',
        ]], $offered, 'the guide offers the choice, its first answer the one taken');

        $this->import($file, dryRun: true, choices: ['unreachable_gross' => 'refuse']);
        self::assertSame([[2, 'unit_price_gross', 'gross_unreachable', ['gross' => '9.99', 'below' => '9.98', 'above' => '10.00']]], $this->rejections());

        $this->import($file, dryRun: true, choices: ['unreachable_gross' => 'sideways']);
        $this->assertImportStopped();

        $this->import($file, dryRun: true, choices: ['unreachable_gross' => 'above']);
        self::assertSame([[2], [], [['line' => 2, 'column' => 'unit_price_gross', 'code' => 'gross_reached', 'params' => ['gross' => '9.99', 'reached' => '10.00']]]], [$this->json()['created'], $this->json()['rejected'], $this->json()['notes']]);

        $this->import($file);
        $this->assertImportStands();
        self::assertSame([[2], [['line' => 2, 'column' => 'unit_price_gross', 'code' => 'gross_reached', 'params' => ['gross' => '9.99', 'reached' => '9.98']]]], [$this->json()['created'], $this->json()['notes']], 'the nearest under it when nothing is chosen');
        $this->em()->clear();
        self::assertSame('8.3167', $this->product('A-2')->getDetails()->unitPriceNet, 'the net price nearest the price reached');
        self::assertSame('9.98', static::getContainer()->get(CustomerPrice::class)->of($this->product('A-2'), 1));
    }

    /**
     * A price taxes included that no net price reaches is kept at the nearest and the product marked « À vérifier » for
     * it, as the note alone may go unread (row 61, ruled 2026-10-22 00:44): a row giving a price the product reaches
     * lifts the doubt, a row naming no price keeps it, and so does the person saving the product's own page.
     */
    public function testAPriceTaxesIncludedNoNetReachesMarksTheProductUntilAPriceIsSet(): void
    {
        $this->company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->signedIn(['product.read', 'product.write']);
        $reasons = function (): array {
            $this->em()->clear();

            return \array_map(static fn (ProductCheckReason $reason): string => $reason->value, $this->product('A-2')->checkReasons(self::everything()));
        };

        $this->import("reference,name,unit_code,unit_price_gross,default_tax_codes\nA-2,Pièce 2,H87,9.99,TVA20\n");
        $this->assertImportStands();
        self::assertContains('price_not_reached', $reasons());

        $this->import("reference,name\nA-2,Pièce deux\n", mode: 'upsert');
        self::assertContains('price_not_reached', $reasons(), 'a row naming no price leaves the doubt');

        $this->import("reference,name,unit_price_gross\nA-2,Pièce deux,12.00\n", mode: 'upsert');
        self::assertNotContains('price_not_reached', $reasons(), 'a price reached lifts it');

        $this->import("reference,name,unit_price_gross\nA-2,Pièce deux,9.99\n", mode: 'upsert');
        self::assertContains('price_not_reached', $reasons());
        $this->getJson($this->companyPath().'/products/'.$this->product('A-2')->getId()->toRfc4122());
        self::assertContains('price_not_reached', $this->arrayAt($this->json(), 'checkReasons'));
        $saved = $this->json();
        $this->sendJson('PUT', $this->companyPath().'/products/'.$this->stringAt($saved, 'id'), array_intersect_key($saved, array_flip(['reference', 'name', 'description', 'kind', 'unitId', 'unitPriceNet', 'costPrice', 'categoryId', 'defaultTaxComponentIds', 'isActive', 'customFields', 'version'])));
        self::assertResponseIsSuccessful();
        self::assertNotContains('price_not_reached', $this->arrayAt($this->json(), 'checkReasons'), 'saved on its page, with the price in front of whoever saved it');
    }

    /**
     * A row names a pack and a supplier's code beside the unit code (F26): each is added, or the one the product
     * already holds under that code is updated, and a code the row does not name is never removed, so a product with
     * several packs or several suppliers keeps them all. The change list shows the code the row names.
     */
    public function testARowAddsOrUpdatesAPackAndASuppliersCode(): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->aVendor('F-002', 'Quincaillerie Sfax');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $header = 'reference,name,unit_code,unit_price_net,barcode,pack_barcode,pack_quantity,supplier_number,supplier_code';

        $this->import("$header\nVIS-1,Vis 1,H87,1,6191234567897,16191234567894,12,F-001,SF-883\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        self::assertSame([['unit', '6191234567897', 1, null], ['pack', '16191234567894', 12, null], ['supplier', 'SF-883', 1, 'F-001']], self::codesAndSuppliers($this->product('VIS-1')));

        $this->import("reference,name,pack_barcode,pack_quantity,supplier_number,supplier_code\nVIS-1,Vis 1,16191234567894,24,F-002,SF-990\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([2], $this->json()['updated']);
        self::assertSame([
            ['line' => 2, 'column' => 'pack_quantity', 'before' => '12', 'after' => '24'],
            ['line' => 2, 'column' => 'supplier_number', 'before' => '', 'after' => 'F-002'],
            ['line' => 2, 'column' => 'supplier_code', 'before' => '', 'after' => 'SF-990'],
        ], $this->json()['changes']);
        $this->em()->clear();
        self::assertSame([['unit', '6191234567897', 1, null], ['pack', '16191234567894', 24, null], ['supplier', 'SF-883', 1, 'F-001'], ['supplier', 'SF-990', 1, 'F-002']], self::codesAndSuppliers($this->product('VIS-1')));

        $this->import("reference,name,pack_barcode,pack_quantity,supplier_number,supplier_code\nVIS-1,Vis 1,16191234567894,,F-002,SF-990\n", mode: 'upsert', dryRun: true);
        self::assertSame([[], [2]], [$this->json()['updated'], $this->json()['unchanged']], 'a pack named without its quantity keeps the one it has');
    }

    /**
     * A product is bought from several vendors, with or without a code of theirs (docs/SPEC.md § 7, 2026-10-20 01:52): a
     * row naming a vendor alone links it, a vendor already linked is no change, and a link the row does not name stays.
     */
    public function testAVendorNamedWithoutACodeLinksTheProductToIt(): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->aVendor('F-002', 'Quincaillerie Sfax');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,supplier_number\nVIS-1,Vis 1,H87,1,F-001\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        self::assertSame(['F-001'], self::vendorNumbers($this->product('VIS-1')));
        self::assertSame([], self::codesAndSuppliers($this->product('VIS-1')));

        $this->import("reference,name,supplier_number\nVIS-1,Vis 1,F-001\n", mode: 'upsert', dryRun: true);
        self::assertSame([[], [2]], [$this->json()['updated'], $this->json()['unchanged']], 'a vendor already linked is no change');

        $this->import("reference,name,supplier_number\nVIS-1,Vis 1,F-002\n", mode: 'upsert');
        self::assertSame([2], $this->json()['updated'], json_encode($this->json()['rejected']) ?: '');
        self::assertSame([['line' => 2, 'column' => 'supplier_number', 'before' => '', 'after' => 'F-002']], $this->json()['changes']);
        $this->em()->clear();
        self::assertSame(['F-001', 'F-002'], self::vendorNumbers($this->product('VIS-1')));
    }

    /** Who a product is bought from is written with the product; a vendor's own code for it only with costs. */
    public function testWhoSeesNoCostNamesAVendorButNoCodeOfTheirs(): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net,supplier_number\nVIS-1,Vis 1,H87,1,F-001\n");
        self::assertSame([2], $this->json()['created'] ?? null, json_encode($this->json()) ?: '');
        $this->em()->clear();
        self::assertSame(['F-001'], self::vendorNumbers($this->product('VIS-1')));

        $this->import("reference,name,supplier_number,supplier_code\nVIS-1,Vis 1,F-001,SF-1\n", mode: 'upsert');
        $this->assertImportStopped();
        self::assertSame(['unknown_columns', ['supplier_code']], [$this->json()['error'] ?? null, $this->json()['columns'] ?? null], 'the code is not theirs to fill');
    }

    /** @return list<string> */
    private static function vendorNumbers(Product $product): array
    {
        return \array_map(static fn (Vendor $vendor): string => $vendor->getNumber(), $product->getVendors());
    }

    /** @return iterable<string, array{string, string, string, array<string, int|string>}> */
    public static function refusedCodeCells(): iterable
    {
        yield 'a pack without its quantity' => ['16191234567894,,,', 'pack_quantity', 'value_required', []];
        yield 'a quantity without its pack' => [',12,,', 'pack_barcode', 'value_required', []];
        yield 'a pack of one piece' => ['16191234567894,1,,', 'pack_quantity', 'invalid_pack_quantity', ['min' => 2, 'max' => 1000000]];
        yield 'a pack that is no whole number' => ['16191234567894,"2,5",,', 'pack_quantity', 'invalid_pack_quantity', ['min' => 2, 'max' => 1000000]];
        yield 'a supplier code without its supplier' => [',,,SF-883', 'supplier_number', 'value_required', []];
        yield 'a supplier the company does not have' => [',,F-404,SF-883', 'supplier_number', 'unknown_vendor', ['number' => 'F-404']];
        yield 'a pack code with a wrong check digit' => ['16191234567895,12,,', 'pack_barcode', 'invalid_barcode', []];
    }

    /**
     * A supplier's code set aside is a cost reader's to see: the report says it to whoever imported, who reads costs, but
     * the product's « À vérifier », which every reader of products reads, names the column and why, never the code.
     */
    public function testASupplierCodeSetAsideIsNotWrittenWhereEveryReaderReadsIt(): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,supplier_number,supplier_code\nVIS-9,Vis 9,H87,1,F-001,6190000000018\n");

        $this->assertImportStands();
        self::assertContains(['line' => 2, 'column' => 'supplier_code', 'code' => 'set_aside', 'params' => ['value' => '6190000000018', 'reason' => 'invalid_barcode']], $this->arrayAt($this->json(), 'notes'));
        $this->em()->clear();
        $note = (string) $this->product('VIS-9')->getCheckMark()->note;
        self::assertStringNotContainsString('6190000000018', $note);
        self::assertStringContainsString('mis de côté', $note);
    }

    /**
     * A unit code whose check digit fails is set aside rather than losing the product: written without it, marked
     * « À vérifier » with the code as the file wrote it, and said on that cell (docs/SPEC.md § 7, 2026-10-22 18:09).
     */
    public function testAUnitCodeWhoseCheckDigitFailsIsSetAsideAndTheProductMarked(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->import("reference,name,unit_code,unit_price_net,barcode\nVIS-9,Vis 9,H87,1,6190000000018\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'] ?? null);
        self::assertSame([], $this->rejections());
        self::assertContains(['line' => 2, 'column' => 'barcode', 'code' => 'set_aside', 'params' => ['value' => '6190000000018', 'reason' => 'invalid_barcode']], $this->arrayAt($this->json(), 'notes'));
        $this->em()->clear();
        $product = $this->product('VIS-9');
        self::assertSame([], $product->getBarcodes(), 'nothing invalid is stored');
        self::assertSame("Code-barres du fichier\u{a0}: «\u{a0}6190000000018\u{a0}», mis de côté\u{a0}: son chiffre de contrôle ne correspond pas.", $product->getCheckMark()->note);
    }

    /**
     * Each code cell is refused on its own column, the pair it belongs to named where one half is missing.
     *
     * @param array<string, int|string> $params
     */
    #[DataProvider('refusedCodeCells')]
    public function testACodeCellIsRefusedOnItsOwnColumn(string $cells, string $column, string $code, array $params): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,pack_barcode,pack_quantity,supplier_number,supplier_code\nVIS-1,Vis 1,H87,1,$cells\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2, $column, $code, $params]], $this->rejections());
    }

    /**
     * A supplier's code is a cost reader's to write (F23): the columns are not offered to anybody else, nor while the
     * suppliers module is off, and an upsert by somebody who sees no cost keeps every supplier code and the cost.
     */
    public function testSupplierCodesAreACostReadersAndKeptFromAnybodyElse(): void
    {
        $this->aVendor('F-001', 'Sotumag');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import("reference,name,unit_code,unit_price_net,cost_price,supplier_number,supplier_code\nVIS-1,Vis 1,H87,1,0.4,F-001,SF-883\n");
        $this->assertImportStands();
        self::assertContains('supplier_code', $this->guide());

        $this->company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company is there');
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['product.read', 'product.write'], 'writer');
        $this->login('writer@twes.local', 'password-1234');
        self::assertNotContains('supplier_code', $this->guide());
        $this->import("reference,name,pack_barcode,pack_quantity\nVIS-1,Vis 1 inox,16191234567894,6\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([2], $this->json()['updated'], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        $screw = $this->product('VIS-1');
        self::assertSame([['pack', '16191234567894', 6, null], ['supplier', 'SF-883', 1, 'F-001']], self::codesAndSuppliers($screw));
        self::assertSame('0.4000', $screw->getDetails()->costPrice);

        $this->company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company is there');
        $this->em()->persist(ModuleState::of($this->company, 'vendors', false, self::heldNow()));
        $this->em()->flush();
        $this->login('shop@twes.local', 'password-1234');
        self::assertNotContains('supplier_code', $this->guide(), 'no supplier to name while the module is off');
    }

    private function aVendor(string $number, string $name): void
    {
        $this->em()->persist(Vendor::create($this->company, $number, new VendorProfile($name), self::heldNow()));
        $this->em()->flush();
    }

    /** @return list<array{string, string, int, string|null}> */
    private static function codesAndSuppliers(Product $product): array
    {
        return \array_map(static fn (ProductBarcode $row): array => [$row->getRole()->value, $row->getCode(), $row->getQuantity(), $row->getSupplier()?->getNumber()], $product->getBarcodes());
    }

    /**
     * A file writes one code, the UNIT code (docs/SPEC.md § 7, 2026-09-22 11:05): a new one replaces the unit row and
     * leaves the product's pack alone, which the file has no column for.
     */
    public function testAnUpsertedBarcodeReplacesTheUnitCodeAndKeepsThePacks(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $screw = $this->product('VIS-6X40');
        $screw->replaceBarcodes([new BarcodeLine(BarcodeRole::Unit, new Barcode('6191234567897'), 1), new BarcodeLine(BarcodeRole::Pack, new Barcode('16191234567894'), 100)], self::heldNow());
        self::inATransaction(fn () => $this->em()->flush());
        $this->em()->clear();

        $this->import("reference,name,barcode\nVIS-6X40,,036000291452\n", mode: 'upsert');

        $this->assertImportStands();
        $this->em()->clear();
        self::assertSame([['unit', '036000291452', 1], ['pack', '16191234567894', 100]], self::codes($this->product('VIS-6X40')));
    }

    /**
     * A product may answer to several unit codes, and a file writes one: it takes the place of the one the file would
     * show, the first, and every other stays; a code the product holds already changes nothing.
     */
    public function testAnUpsertedBarcodeKeepsTheProductsOtherUnitCodes(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import($this->twoProducts());
        $this->assertImportStands();
        $screw = $this->product('VIS-6X40');
        $screw->replaceBarcodes([new BarcodeLine(BarcodeRole::Unit, new Barcode('3017620422003'), 1), new BarcodeLine(BarcodeRole::Unit, new Barcode('6191234567897'), 1), new BarcodeLine(BarcodeRole::Pack, new Barcode('16191234567894'), 100)], self::heldNow());
        self::inATransaction(fn () => $this->em()->flush());
        $this->em()->clear();

        $this->import("reference,name,barcode\nVIS-6X40,,6191234567897\n", mode: 'upsert', dryRun: true);
        self::assertSame([[], [2]], [$this->json()['updated'], $this->json()['unchanged']], 'a code already held is no change');

        $this->import("reference,name,barcode\nVIS-6X40,,8000000000019\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([['line' => 2, 'column' => 'barcode', 'before' => '3017620422003', 'after' => '8000000000019']], $this->json()['changes']);
        $this->em()->clear();
        self::assertSame([['unit', '6191234567897', 1], ['unit', '8000000000019', 1], ['pack', '16191234567894', 100]], self::codes($this->product('VIS-6X40')));
    }

    public function testARowNamesWhereTheProductNormallyLivesByTheLocationsCode(): void
    {
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER.",home_location\nVIS-6X40,Vis 6x40 zinguée,goods,H87,,1.000,,,,,,Z1\n");

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [2], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [self::untaxed(2)], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(1, $this->numberOf(
            'SELECT COUNT(*) FROM product_home_location h JOIN product p ON p.id = h.product_id'
            .' JOIN stock_location l ON l.id = h.location_id WHERE p.reference = ? AND l.code = ?',
            ['VIS-6X40', 'Z1'],
        ));
    }

    /**
     * A shop's full row names its supplier and where the product lives: the supplier link written with the product
     * and the home and reorder point written beside it must all stand, on every row of the file.
     */
    public function testANewProductNamingItsSupplierAndItsHomeKeepsBoth(): void
    {
        $this->aZoneCoded('Z1');
        $this->aVendor('F-001', 'Fer et Fils');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import("reference,name,unit_code,unit_price_net,supplier_number,home_location,reorder_point\nVIS-1,Vis 1,H87,1.000,F-001,Z1,5\nVIS-2,Vis 2,H87,1.000,F-001,Z1,3\n");

        $this->assertImportStands();
        self::assertSame([2, 3], $this->importReport()['created'] ?? null);
        self::assertSame(2, $this->numberOf('SELECT COUNT(*) FROM product_vendor pv JOIN product p ON p.id = pv.product_id WHERE p.reference IN (?, ?)', ['VIS-1', 'VIS-2']));
        self::assertSame(2, $this->numberOf('SELECT COUNT(*) FROM product_home_location h JOIN product p ON p.id = h.product_id WHERE p.reference IN (?, ?)', ['VIS-1', 'VIS-2']));
    }

    /** Its codes are the product's own rows as its suppliers are, and a reorder point re-reads it as a home does. */
    public function testANewProductNamingItsCodeAndItsReorderPointKeepsBoth(): void
    {
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write']);
        $this->import("reference,name,unit_code,unit_price_net,barcode,home_location,reorder_point\nCLOU-1,Clou 1,H87,1.000,6191234567880,Z1,5\nCLOU-2,Clou 2,H87,1.000,6191234567897,Z1,3\n");
        $this->assertImportStands();
        self::assertSame([2, 3], $this->importReport()['created'] ?? null);
        self::assertSame(2, $this->numberOf('SELECT COUNT(*) FROM product_barcode b JOIN product p ON p.id = b.product_id WHERE p.reference IN (?, ?)', ['CLOU-1', 'CLOU-2']));
    }

    /**
     * A file is many rows, and a row's home must leave the unit of work as its product does. A home persisted and
     * left managed still points at the product the row detached after writing it, and the NEXT row's flush walks
     * that association, finds an object it no longer knows, and takes it for a new entity — so the second row of a
     * two-row file dies where the first passed. The same class as `Establishment#company`, one association along.
     */
    public function testEveryRowOfAFileGetsItsHome(): void
    {
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(
            self::HEADER.",home_location\n"
            ."VIS-6X40,Vis 6x40 zinguée,goods,H87,,1.000,,,,,,Z1\n"
            ."VIS-8X60,Vis 8x60 zinguée,goods,H87,,2.000,,,,,,Z1\n"
            ."ECR-M8,Écrou M8,goods,H87,,0.300,,,,,,Z1\n",
        );

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [2, 3, 4], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [self::untaxed(2), self::untaxed(3), self::untaxed(4)], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(3, $this->numberOf(
            'SELECT COUNT(*) FROM product_home_location h JOIN stock_location l ON l.id = h.location_id'
            .' WHERE l.code = ?',
            ['Z1'],
        ));
        $managed = $this->em()->getUnitOfWork()->getIdentityMap();
        self::assertSame([], $managed[ProductHomeLocation::class] ?? [], 'no home a row wrote is still managed');
    }

    public function testARowSetsTheReorderPointOfTheEstablishmentItsHomeIsIn(): void
    {
        // docs/SPEC.md § 7, 2026-09-24 11:40: a reorder point per product per establishment, and an import column.
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER.",reorder_point\nVIS-6X40,Vis 6x40 zinguée,goods,H87,,1.000,,,,,,12\n");

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [2], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [self::untaxed(2)], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(['12.000'], $this->pointsOf('VIS-6X40'), 'the company has one establishment, so the row needs no home to say which');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $sfax = Establishment::create($company, 'SFAX', 'Sfax', false, self::heldNow());
        $sfax->switchTo(false, self::heldNow());
        $this->em()->persist($sfax);
        $this->em()->flush();
        $this->import("reference,name,reorder_point\nVIS-6X40,Vis 6x40 zinguée,6\n", mode: 'upsert');
        $this->assertImportStands();
        self::assertSame(['6.000'], $this->pointsOf('VIS-6X40'), 'one switched off is no choice, so the row still needs no home');
        $this->em()->getConnection()->executeStatement("UPDATE establishment SET is_active = true WHERE code = 'SFAX'");
        $this->em()->clear();
        $this->import("reference,name,reorder_point\nVIS-6X40,Vis 6x40 zinguée,5\n", mode: 'upsert');
        $this->assertImportStopped();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame(['reorder_point', 'ambiguous_establishment'], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null], 'two establishments and no home: the file cannot say which');

        $this->import("reference,name,home_location,reorder_point\nVIS-6X40,Vis 6x40 zinguée,Z1,5\n", mode: 'upsert');
        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'home_location', 'before' => '', 'after' => 'Z1'], ['line' => 2, 'column' => 'reorder_point', 'before' => '6.000', 'after' => '5.000']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(['5.000'], $this->pointsOf('VIS-6X40'), 'the home names the establishment');

        $this->import("reference,name,home_location,reorder_point\nVIS-6X40,Vis 6x40 zinguée,Z1,-1\n", mode: 'upsert');
        $this->assertImportStopped();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame(['reorder_point', 'invalid_quantity'], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null]);

        // A point its unit cannot count is the inventory's refusal, said as a stock quantity's is, with the unit.
        $this->import("reference,name,home_location,reorder_point\nVIS-6X40,Vis 6x40 zinguée,Z1,2.5\n", mode: 'upsert');
        $this->assertImportStopped();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertIsArray($rejected[0]['params'] ?? null);
        self::assertSame(['reorder_point', 'quantity_decimals', 0], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null, $rejected[0]['params']['decimals'] ?? null]);

        $this->import("reference,name,home_location,reorder_point\nVIS-6X40,Vis 6x40 zinguée,Z1,\n", mode: 'upsert');
        $this->assertImportStands();
        self::assertSame(['5.000'], $this->pointsOf('VIS-6X40'), 'a blank cell keeps what is there');
    }

    /** @return list<string> the product's reorder points' quantities */
    private function pointsOf(string $reference): array
    {
        $quantities = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT r.quantity FROM product_reorder_point r JOIN product p ON p.id = r.product_id WHERE p.reference = ?',
            [$reference],
        );

        return \array_map(static fn (mixed $quantity): string => \is_string($quantity) ? $quantity : '', $quantities);
    }

    /**
     * An upsert says per product what changes, old to new, as the file writes it: its own cells, where it normally
     * lives, its reorder point and its stock; a row that changes nothing is counted apart (ruling 5).
     */
    public function testAnUpsertSaysWhatChangesAndWhatDoesNot(): void
    {
        $this->stockKept();
        $this->aZoneCoded('Z1');
        $this->aZoneCoded('Z2');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.write']);
        $this->import("reference,name,unit_code,unit_price_net,cost_price,home_location,reorder_point,stock_count\nVIS-6X40,Vis,H87,1,0.2,Z1,5,10\nVIS-8X60,Vis 8,H87,2,,,,\n");
        $this->assertImportStands();

        $this->import("reference,name,unit_price_net,cost_price,home_location,reorder_point,stock_count\nVIS-6X40,Vis,1.25,0.2,Z2,7,12\nVIS-8X60,Vis 8,2,,,,\n", mode: 'upsert', dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2], [3]], [$this->json()['updated'], $this->json()['unchanged']]);
        self::assertSame([
            ['line' => 2, 'column' => 'unit_price_net', 'before' => '1.0000', 'after' => '1.2500'],
            ['line' => 2, 'column' => 'home_location', 'before' => 'Z1', 'after' => 'Z2'],
            ['line' => 2, 'column' => 'reorder_point', 'before' => '5.000', 'after' => '7.000'],
            // Counted where it now lives, which held nothing yet.
            ['line' => 2, 'column' => 'stock_count', 'before' => '0', 'after' => '12'],
        ], $this->json()['changes']);
    }

    /** A blank cell keeps what is there, like every other cell: a file that does not mention homes does not clear them. */
    public function testAnUpsertLeavingTheHomeBlankKeepsIt(): void
    {
        $this->aZoneCoded('Z1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import(self::HEADER.",home_location\nVIS-6X40,Vis 6x40 zinguée,goods,H87,,1.000,,,,,,Z1\n");
        $this->assertImportStands();

        $this->import("reference,name,home_location\nVIS-6X40,Vis 6x40 inox,\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'name', 'before' => 'Vis 6x40 zinguée', 'after' => 'Vis 6x40 inox']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(1, $this->numberOf(
            'SELECT COUNT(*) FROM product_home_location h JOIN stock_location l ON l.id = h.location_id'
            .' JOIN product p ON p.id = h.product_id WHERE p.reference = ? AND l.code = ?',
            ['VIS-6X40', 'Z1'],
        ));
    }

    /**
     * A refused row says every fault it holds at once, in the template's column order (docs/SPEC.md § 7, 2026-10-09
     * 10:40, ruling 9), so a person fixes the file in one pass; a home that cannot be found is not followed by a
     * reorder point refused for want of it.
     */
    public function testARefusedRowListsEveryFaultAtOnce(): void
    {
        $second = Establishment::create($this->company, 'LYON', 'Lyon', false, self::heldNow());
        $this->em()->persist($second);
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(
            "reference,name,kind,unit_code,category,unit_price_net,cost_price,default_tax_codes,active,home_location,reorder_point\n"
            ."ART-1,Tout faux,meuble,XYZ,Inconnue,5%,\"1,23456\",ZZ,peut-être,ZZZ,-1\n"
            ."ART-2,Sans maison,goods,H87,,1.000,,,,ZZZ,5\n",
            dryRun: true,
        );

        $this->assertImportStands();
        self::assertSame([
            [2, 'kind', 'not_one_of'],
            [2, 'unit_code', 'unknown_unit'],
            [2, 'category', 'unknown_category'],
            [2, 'unit_price_net', 'percent_sign'],
            [2, 'cost_price', 'too_many_decimals'],
            [2, 'default_tax_codes', 'unknown_tax_code'],
            [2, 'active', 'not_yes_or_no'],
            [2, 'home_location', 'unknown_location'],
            [2, 'reorder_point', 'invalid_quantity'],
            [3, 'home_location', 'unknown_location'],
        ], \array_map(static fn (array $row): array => \array_slice($row, 0, 3), $this->rejections()));
    }

    /** A code no location has, and a code two establishments share: named, never guessed at. */
    public function testAHomeThatCannotBeResolvedRejectsTheRowNamingTheCell(): void
    {
        $now = self::heldNow();
        $this->aZoneCoded('Z1');
        $second = Establishment::create($this->company, 'LYON', 'Lyon', false, $now);
        $this->em()->persist($second);
        $this->em()->flush();
        $this->locations()->save(StockLocation::create($second, $this->manageLocations()->defaultOf($second), StockLocationKind::Zone, 'Z1', 'Zone froide', $now));
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(
            "reference,name,unit_code,unit_price_net,home_location\n"
            ."ART-1,Inconnu,H87,1.000,ZZZ\n"
            ."ART-2,Partagé,H87,1.000,Z1\n",
            dryRun: true,
        );

        $this->assertImportStands();
        $rejected = \array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [2, 'home_location', 'unknown_location', ['code' => 'ZZZ']],
            [3, 'home_location', 'ambiguous_location', ['code' => 'Z1']],
        ], $rejected);

        // Not a dry run this time: a rejected row leaves NO product behind. The home is resolved before anything is
        // written, and a file with any rejection is rolled back whole — so neither half can land on its own.
        $this->import(
            "reference,name,unit_code,unit_price_net,home_location\nART-1,Inconnu,H87,1.000,ZZZ\n",
        );

        // A real import that rejects a row answers 422, where a preview of the same file answers 200.
        $this->assertImportStopped();
        self::assertFalse($this->json()['committed'] ?? null);
        self::assertSame(0, $this->products());
    }

    /**
     * A company that keeps no stock has nowhere to put a product, so its file is not asked for a shelf — and one
     * naming the column is refused for it, rather than having the cell quietly dropped.
     */
    public function testACompanyWithoutStockIsNeverAskedWhereAProductLives(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'company.read', 'company.settings']);
        // Orders to vendors need the stock, so they go first.
        $this->sendJson('PUT', $this->companyPath().'/modules/purchases', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->companyPath().'/modules/inventory', ['enabled' => false]);
        self::assertResponseIsSuccessful();

        $this->getJson($this->companyPath().'/imports/products');

        self::assertResponseIsSuccessful();
        $columns = $this->arrayAt($this->json(), 'columns');
        $keys = \array_map(static fn (mixed $column): mixed => \is_array($column) ? ($column['key'] ?? null) : null, $columns);
        self::assertNotContains('home_location', $keys);

        $this->import(self::HEADER.",home_location\nVIS-6X40,Vis,goods,H87,,1.000,,,,,,Z1\n", dryRun: true);

        $this->assertImportStopped();
        self::assertStringContainsString('home_location', json_encode($this->json(), \JSON_THROW_ON_ERROR));
    }

    private function aZoneCoded(string $code): void
    {
        $now = self::heldNow();
        $establishment = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0];
        $this->locations()->save(StockLocation::create($establishment, $this->manageLocations()->defaultOf($establishment), StockLocationKind::Zone, $code, 'Zone froide', $now));
        $this->em()->flush();
    }

    private function manageLocations(): ManageStockLocations
    {
        $manage = static::getContainer()->get(ManageStockLocations::class);
        self::assertInstanceOf(ManageStockLocations::class, $manage);

        return $manage;
    }

    private function locations(): StockLocationRepository
    {
        $locations = static::getContainer()->get(StockLocationRepository::class);
        self::assertInstanceOf(StockLocationRepository::class, $locations);

        return $locations;
    }

    public function testSomebodyWhoCannotWriteProductsIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['product.read']);

        $this->import($this->twoProducts(), dryRun: true);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @return array{line: int, column: string, code: string, params: array{}} what the preview says of a new product left without a tax */
    private static function untaxed(int $line): array
    {
        return ['line' => $line, 'column' => 'default_tax_codes', 'code' => 'no_taxes', 'params' => []];
    }

    private function twoProducts(): string
    {
        return self::HEADER
            ."\nVIS-6X40,Vis 6x40 zinguée,goods,H87,Visserie,\"0,45\",\"0,22\",6191234567897,TVA19,non,A12"
            ."\nMO-TOUR,Tournage à l'heure,service,HUR,,45.000,,,,,\n";
    }

    private function productOf(string $reference): Product
    {
        $this->em()->clear();
        $product = static::getContainer()->get(ProductRepository::class)->ofReferenceInCompany($reference, $this->company->getId());
        self::assertNotNull($product, $reference);

        return $product;
    }

    private static function everything(): ProductCheckScope
    {
        return new ProductCheckScope(keepsStock: true, chargesVat: true, seesCosts: true);
    }

    /**
     * @param list<string>          $switches
     * @param array<string, string> $choices
     */
    private function import(string $contents, string $mode = 'create', bool $dryRun = false, string $name = 'products.csv', array $switches = [], array $choices = []): void
    {
        $this->importFile($this->companyPath().'/import-jobs/products', $name, $contents, ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0', 'switches' => $switches, 'choices' => $choices]);
    }

    /** The company keeps stock of its goods. */
    private function stockKept(): void
    {
        $this->companySetting('article.stock_tracking', true);
    }

    /** A company setting, on the company read again: the client reboots the kernel between requests, which detaches it. */
    private function companySetting(string $key, bool|string $value): void
    {
        $this->company = $this->found();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), $key, $value, self::heldNow()));
        $this->em()->flush();
    }

    private function found(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);

        return $company;
    }

    /** @return array{bool, string|null} whether the guide starts a switch ticked, and the answer a choice starts on */
    private function switchDefault(string $key): array
    {
        $this->client->request('GET', $this->companyPath().'/imports/products', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        foreach ($this->arrayAt($this->json(), 'switches') as $switch) {
            self::assertIsArray($switch);
            if ($key === ($switch['key'] ?? null)) {
                self::assertIsBool($switch['ticked'] ?? null);
                self::assertTrue(null === $switch['answer'] || \is_string($switch['answer']));

                return [$switch['ticked'], $switch['answer']];
            }
        }
        self::fail(\sprintf('The guide offers no switch %s.', $key));
    }

    /** @return list<string> the column keys the guide lists, and its switches */
    private function guide(): array
    {
        $this->client->request('GET', $this->companyPath().'/imports/products', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $keys = [];
        foreach ([...$this->arrayAt($this->json(), 'columns'), ...$this->arrayAt($this->json(), 'switches')] as $entry) {
            self::assertIsArray($entry);
            self::assertIsString($entry['key'] ?? null);
            $keys[] = $entry['key'];
        }

        return $keys;
    }

    private function onHand(string $reference, string $locationCode): string
    {
        $sum = $this->em()->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(m.quantity), 0) FROM stock_movement m JOIN product p ON p.id = m.product_id JOIN stock_location l ON l.id = m.location_id WHERE p.reference = ? AND l.code = ?',
            [$reference, $locationCode],
        );
        self::assertIsNumeric($sum);

        return number_format((float) $sum, 3, '.', '');
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('shop@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function products(): int
    {
        return $this->numberOf('SELECT COUNT(*) FROM product WHERE company_id = ?', [$this->company->getId()->toRfc4122()]);
    }

    /** @param list<string> $parameters */
    private function numberOf(string $sql, array $parameters = []): int
    {
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function product(string $reference): Product
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['reference' => $reference]);
        self::assertInstanceOf(Product::class, $product);

        return $product;
    }

    private function taxId(string $code): string
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax->getId()->toRfc4122();
    }

    /** @return list<array{string, string, int}> */
    private static function codes(Product $product): array
    {
        return \array_map(static fn (ProductBarcode $row): array => [$row->getRole()->value, $row->getCode(), $row->getQuantity()], $product->getBarcodes());
    }
}
