<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Application\KeepProductHomes;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The stock a company already has, imported from a file (docs/SPEC.md § 8 row 59, § 7 2026-10-09 10:40 (6)). A row
 * names a product, by its reference or its unit code, and either ADDS goods (`stock_add`, a receipt) or COUNTS them
 * (`stock_count`, what is there, so the same file twice leaves the same stock rather than twice as much).
 *
 * A row is found again by its product AND its place, however it names them: only the same pair twice is a duplicate.
 */
final class OpeningStockImportTest extends ApiTestCase
{
    private const string HEADER = 'reference,barcode,location_code,stock_add,stock_count';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $units = static::getContainer()->get(UnitRepository::class);
        $now = self::heldNow();
        // A quincaillerie counts screws one by one and wire by the kilo: the unit decides how fine a count may be.
        foreach ([['VIS-6X40', 'Vis 6x40', ProductKind::Goods, 'C62', '0.2000'], ['FIL-2', 'Fil de fer 2mm', ProductKind::Goods, 'KGM', null], ['MO-TOUR', 'Tournage', ProductKind::Service, 'C62', null], ['COL-01', 'Colle', ProductKind::Goods, 'C62', null]] as [$reference, $name, $kind, $unitCode, $cost]) {
            $unit = $units->ofCodeInCompany($unitCode, $this->company->getId());
            self::assertNotNull($unit, $unitCode);
            $product = Product::create($this->company, $reference, new ProductDetails($name, null, $kind, '1.000', $cost), $unit, null, [], $now);
            if ('COL-01' === $reference) {
                $product->track(ProductTracking::Lot, $now);
            }
            if ('VIS-6X40' === $reference) {
                $product->replaceBarcodes([new BarcodeLine(BarcodeRole::Unit, new Barcode('6191234567897'), 1)], $now);
            }
            $this->em()->persist($product);
        }
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        // A zone under the establishment's default location, so a file names somewhere other than the site itself.
        $establishment = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0];
        $default = $this->manageLocations()->defaultOf($establishment);
        $this->locations()->save(StockLocation::create($establishment, $default, StockLocationKind::Zone, 'Z1', 'Zone froide', $now));
        $this->em()->flush();
    }

    public function testAPreviewSaysWhatEachRowDoesToTheStockAndStoresNothing(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import($this->twoCounts(), dryRun: true);

        $this->assertImportStands();
        self::assertSame(['committed' => false, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [
            ['line' => 2, 'column' => 'stock_count', 'code' => 'stock_change', 'params' => ['location' => '000', 'before' => '0', 'after' => '120']],
            ['line' => 3, 'column' => 'stock_count', 'code' => 'stock_change', 'params' => ['location' => 'Z1', 'before' => '0.000', 'after' => '7.500']],
        ], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(0, $this->movements());
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM import_run'), 'a preview is not an import');
    }

    public function testEachRowCountsItsProductWhereItSitsAndEveryMovementIsTheImports(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import($this->twoCounts());

        $this->assertImportStands();
        self::assertSame([true, [2, 3]], [$this->json()['committed'] ?? null, $this->json()['created'] ?? null]);
        self::assertSame('120.000', $this->onHand('VIS-6X40', '000'));
        self::assertSame('7.500', $this->onHand('FIL-2', 'Z1'), 'a decimal comma is read as a point, and a kilo counts with decimals');
        $run = $this->em()->getConnection()->fetchAssociative('SELECT id, subject, content_hash, mode, created, updated FROM import_run WHERE company_id = ?', [$this->company->getId()->toRfc4122()]);
        self::assertIsArray($run);
        self::assertSame(['opening-stock', hash('sha256', $this->twoCounts()), 'create', 2, 0], [$run['subject'], $run['content_hash'], $run['mode'], $run['created'], $run['updated']]);
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM stock_movement WHERE import_run_id = ?', [$run['id']]), 'each movement reads as the import’s');
    }

    public function testTheSameFileIsToldItWasAlreadyImportedBeforeItIsConfirmed(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->import($this->twoCounts());
        self::assertArrayHasKey('alreadyImportedAt', $this->json());
        self::assertNull($this->json()['alreadyImportedAt']);

        $this->import($this->twoCounts(), mode: 'upsert', dryRun: true);

        $this->assertImportStands();
        self::assertIsString($this->json()['alreadyImportedAt'] ?? null);
        $this->import(self::HEADER."\nVIS-6X40,,000,,121\n", mode: 'upsert', dryRun: true);
        self::assertArrayHasKey('alreadyImportedAt', $this->json());
        self::assertNull($this->json()['alreadyImportedAt'], 'another file');
    }

    public function testAnAdditionIsAReceiptAtTheProductsCostAndAddsToWhatIsThere(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->import(self::HEADER."\nVIS-6X40,,000,,100\n");
        $this->assertImportStands();

        $this->import(self::HEADER."\n,6191234567897,000,24,\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2]], [$this->json()['created'] ?? null, $this->json()['updated'] ?? null]);
        self::assertSame([['line' => 2, 'column' => 'stock_add', 'code' => 'stock_change', 'params' => ['location' => '000', 'before' => '100', 'after' => '124']]], $this->json()['notes'] ?? null);
        self::assertSame('124.000', $this->onHand('VIS-6X40', '000'));
        $receipt = $this->em()->getConnection()->fetchAssociative("SELECT unit_cost, cost_typed FROM stock_movement WHERE source_type = 'receipt'");
        self::assertSame(['unit_cost' => '0.2000', 'cost_typed' => true], $receipt, 'the product’s own cost, so the valuation holds');
    }

    public function testACostReaderMayGiveTheAdditionItsOwnCost(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'product.cost.read']);

        $this->import("reference,location_code,stock_add,unit_cost\nVIS-6X40,000,10,\"0,2575\"\n");

        $this->assertImportStands();
        self::assertSame('0.2575', $this->em()->getConnection()->fetchOne("SELECT unit_cost FROM stock_movement WHERE source_type = 'receipt'"), 'a cost to the four decimals a price holds');
    }

    /** An addition naming no cost takes the product's cost, or where the company says so its average cost so far. */
    public function testAnAdditionNamingNoCostMayTakeTheAverageCost(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'product.cost.read']);
        $this->import("reference,location_code,stock_add,unit_cost\nVIS-6X40,000,10,\"0,5\"\n");
        $this->assertImportStands();
        // The client reboots the kernel between requests: the company is read again before a setting names it.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'import.stock_cost_fallback', 'average', self::heldNow()));
        $this->em()->flush();

        $this->import("reference,location_code,stock_add\nVIS-6X40,000,10\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([['unit_cost' => '0.5000', 'cost_typed' => true], ['unit_cost' => '0.5000', 'cost_typed' => false]], $this->em()->getConnection()->fetchAllAssociative("SELECT unit_cost, cost_typed FROM stock_movement WHERE source_type = 'receipt' ORDER BY at, id"), 'the average, not the product’s 0.2000, and no price anybody typed');
    }

    public function testSomebodyWhoCannotReadCostsIsNotAskedForOne(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import("reference,location_code,stock_add,unit_cost\nVIS-6X40,000,10,0.25\n", dryRun: true);

        $this->assertImportStopped();
        self::assertSame(['unit_cost'], $this->json()['columns'] ?? null);
    }

    /** The point of the pair: one product at two places is two things; the same pair, however named, is one thing twice. */
    public function testTheSamePairTwiceIsADuplicateHoweverEachRowNamesIt(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nVIS-6X40,,000,,1\nVIS-6X40,,Z1,,2\n,6191234567897,000,3,\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([2, 3], $this->json()['created'] ?? null);
        self::assertSame([[4, 'barcode', 'duplicate_in_file', ['line' => 2]]], $this->rejected());
    }

    public function testWithoutALocationTheQuantityGoesToTheProductsHomeElseTheOnlyEstablishmentsPlace(): void
    {
        $zone = $this->locations()->ofCodeInCompany('Z1', $this->company->getId())[0];
        $screw = $this->productId('VIS-6X40');
        static::getContainer()->get(KeepProductHomes::class)->set($this->company, $screw, $zone->getId(), null);
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nVIS-6X40,,,,5\nFIL-2,,,,2\n");

        $this->assertImportStands();
        self::assertSame(['5.000', '2.000'], [$this->onHand('VIS-6X40', 'Z1'), $this->onHand('FIL-2', '000')]);
    }

    public function testACompanyWithSeveralEstablishmentsMustSayWhichOne(): void
    {
        $this->secondEstablishment();
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nFIL-2,,,,2\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2, 'location_code', 'location_needed', []]], $this->rejected());

        // The other one switched off is no choice any more: the only one left is meant.
        $this->em()->getConnection()->executeStatement("UPDATE establishment SET is_active = false WHERE code = 'LYON'");
        $this->em()->clear();
        $this->import(self::HEADER."\nFIL-2,,,,2\n");
        $this->assertImportStands();
        self::assertSame([], $this->rejected());
        self::assertSame('2.000', $this->onHand('FIL-2', '000'));
    }

    public function testEveryRejectedRowCarriesACodeAndItsParameters(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(
            self::HEADER
            ."\n,,000,,1"
            ."\nFIL-2,,000,,"
            ."\nVIS-6X40,,000,1,1"
            ."\nINCONNU,,000,,1"
            ."\n,0000000000000,000,,1"
            ."\nFIL-2,6191234567897,000,,1"
            ."\nVIS-6X40,,ZZZ,,1"
            ."\nMO-TOUR,,000,,1"
            ."\nVIS-6X40,,Z1,,deux"
            ."\nCOL-01,,000,,4"
            ."\nFIL-2,,Z1,-3,\n",
            dryRun: true,
        );

        $this->assertImportStands();
        self::assertSame([
            [2, 'reference', 'value_required', []],
            [3, 'stock_count', 'quantity_required', []],
            [4, 'stock_count', 'stock_add_and_count', []],
            [5, 'reference', 'unknown_product', ['reference' => 'INCONNU']],
            [6, 'barcode', 'unknown_barcode', ['code' => '0000000000000']],
            [7, 'barcode', 'barcode_not_the_reference', ['code' => '6191234567897', 'reference' => 'FIL-2']],
            [8, 'location_code', 'unknown_location', ['code' => 'ZZZ']],
            [9, 'reference', 'not_stocked', ['reference' => 'MO-TOUR']],
            [10, 'stock_count', 'invalid_quantity', []],
            [11, 'reference', 'lot_tracked', ['reference' => 'COL-01']],
            [12, 'stock_add', 'quantity_not_positive', []],
        ], $this->rejected());
    }

    /**
     * The goods counted for a product merged away are not those of the product kept: a row naming it is refused, and
     * says which product to count instead.
     */
    public function testARowNamingAProductMergedAwayIsRefusedNamingTheProductKept(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $kept = $this->productId('VIS-6X40')->toRfc4122();
        $this->em()->getConnection()->executeStatement('UPDATE product SET merged_into_id = ?, is_active = false WHERE id = ?', [$kept, $this->productId('FIL-2')->toRfc4122()]);

        $this->import(self::HEADER."\nFIL-2,,000,,4\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2, 'reference', 'product_merged', ['reference' => 'FIL-2', 'kept' => 'VIS-6X40']]], $this->rejected());
    }

    /**
     * A refused row says every fault it holds at once, in the template's column order (docs/SPEC.md § 7, 2026-10-09
     * 10:40, ruling 9). A product the company has not is not followed by its place, which is found through the
     * product; a quantity refused is not followed by a « fill one in ».
     */
    public function testARefusedRowListsEveryFaultAtOnce(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nMO-TOUR,,ZZZ,1,1\nINCONNU,,ZZZ,5%,\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([
            [2, 'reference', 'not_stocked'],
            [2, 'location_code', 'unknown_location'],
            [2, 'stock_count', 'stock_add_and_count'],
            [3, 'reference', 'unknown_product'],
            [3, 'stock_add', 'percent_sign'],
        ], \array_map(static fn (array $row): array => \array_slice($row, 0, 3), $this->rejected()));
    }

    /** A quantity is refused saying what its unit counts in, and what a count or a receipt takes. */
    public function testAQuantityIsRefusedSayingWhatItsUnitAndItsWayIn(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nVIS-6X40,,000,,1.5\nFIL-2,,000,,-2\nFIL-2,,Z1,0,\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([
            [2, 'stock_count', 'quantity_decimals', ['unit' => 'Unité', 'decimals' => 0]],
            [3, 'stock_count', 'count_negative', []],
            [4, 'stock_add', 'quantity_not_positive', []],
        ], $this->rejected());
    }

    /** A code names one place per establishment, so a company with two sites using the same code is asked, not guessed. */
    public function testALocationCodeTwoEstablishmentsShareIsRefusedRatherThanGuessed(): void
    {
        $now = self::heldNow();
        $second = $this->secondEstablishment();
        $this->locations()->save(StockLocation::create($second, $this->manageLocations()->defaultOf($second), StockLocationKind::Zone, 'Z1', 'Zone froide', $now));
        $this->em()->flush();
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nVIS-6X40,,Z1,,1\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([[2, 'location_code', 'ambiguous_location', ['code' => 'Z1']]], $this->rejected());
    }

    public function testCreateModeRefusesAPlaceAlreadyStockedAndUpsertCountsItAgainToTheSameStock(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->import($this->twoCounts());
        $this->assertImportStands();

        $this->import($this->twoCounts(), dryRun: true);
        self::assertSame([[2, 'reference', 'already_counted', []], [3, 'reference', 'already_counted', []]], $this->rejected());
        $this->import(self::HEADER."\nVIS-6X40,,000,5,\n", dryRun: true);
        self::assertSame([[2, 'reference', 'already_stocked', ['location' => '000']]], $this->rejected(), 'an addition file run twice in create mode adds nothing twice');

        $this->import($this->twoCounts(), mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2, 3]], [$this->json()['created'] ?? null, $this->json()['updated'] ?? null]);
        self::assertSame(['120.000', '7.500'], [$this->onHand('VIS-6X40', '000'), $this->onHand('FIL-2', 'Z1')], 'a count says what is there, so the same file twice leaves the same stock');
    }

    /**
     * Two files in « create » mode at once, each adding the same product at the same place, would both read nothing
     * there and both add: what a row finds there is read under the lock every movement of that stock takes, held until
     * the file commits, so the second file reads the first's goods and is refused. The test's own transaction outlives
     * the request, so the lock the import took is still there to read.
     */
    public function testARowReadsWhatIsThereUnderTheLockOfThatStock(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import(self::HEADER."\nVIS-6X40,,000,5,\n");

        $this->assertImportStands();
        $place = $this->em()->getConnection()->fetchOne('SELECT id FROM stock_location WHERE code = ? AND company_id = ?', ['000', $this->company->getId()->toRfc4122()]);
        self::assertIsString($place);
        self::assertSame(1, $this->number(
            "SELECT COUNT(*) FROM pg_locks l, (SELECT hashtextextended(?, 0) AS k) h WHERE l.locktype = 'advisory' AND l.pid = pg_backend_pid()"
            .' AND l.classid::bigint = ((h.k >> 32) & 4294967295) AND l.objid::bigint = (h.k & 4294967295)',
            ['stock:'.$this->productId('VIS-6X40')->toRfc4122().':'.$place],
        ), 'the stock of that product at that place is locked');
    }

    /**
     * A file sent again under the key it was first sent with (the answer was lost) is answered as the first time and
     * adds nothing more; another file under that key is refused. The browser writes the form's boundary anew each time,
     * so what is compared is the fields and each file's name and contents, never the raw body.
     */
    public function testTheSameFileSentAgainUnderItsKeyIsAnsweredOnceAndAnotherFileIsRefused(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $key = [Submissions::KEY_SERVER => Uuid::v4()->toRfc4122()];
        $this->import(self::HEADER."\nVIS-6X40,,000,5,\n", server: $key);
        $this->assertImportStands();
        $first = $this->json();

        $this->import(self::HEADER."\nVIS-6X40,,000,5,\n", server: $key);

        $this->assertImportStands();
        self::assertResponseHeaderSame(Submissions::REPLAYED_HEADER, 'true');
        self::assertSame($first, $this->json());
        self::assertSame('5.000', $this->onHand('VIS-6X40', '000'), 'added once');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM import_run WHERE company_id = ?', [$this->company->getId()->toRfc4122()]));

        $this->import(self::HEADER."\nVIS-6X40,,000,6,\n", server: $key);

        $this->assertImportStopped();
        self::assertSame(Submissions::KEY_REUSED, $this->json()['type'] ?? null);
        self::assertSame('5.000', $this->onHand('VIS-6X40', '000'));
    }

    /** A count taken before a receipt or a sale, imported after it, would erase it: it is asked to be ticked first. */
    public function testACountWhereGoodsMovedSinceTheLastCountWaitsForRecompter(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->import($this->twoCounts());
        $zero = $this->locations()->ofCodeInCompany('000', $this->company->getId())[0];
        static::getContainer()->get(KeepStock::class)->receive($this->company, $this->productId('VIS-6X40'), $zero->getId(), '10', null);

        $this->import(self::HEADER."\nVIS-6X40,,000,,118\nFIL-2,,Z1,,7\n", mode: 'upsert', dryRun: true);
        self::assertSame([[2, 'stock_count', 'moved_since_count', ['location' => '000']]], $this->rejected(), 'the wire was not touched since its count');

        $this->import(self::HEADER."\nVIS-6X40,,000,,118\nFIL-2,,Z1,,7\n", mode: 'upsert', switches: ['recount']);

        $this->assertImportStands();
        self::assertSame(['118.000', '7.000'], [$this->onHand('VIS-6X40', '000'), $this->onHand('FIL-2', 'Z1')]);
    }

    public function testTheGuideOffersRecompter(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->client->request('GET', '/api/companies/'.$this->company->getId()->toRfc4122().'/imports/opening-stock', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame([['key' => 'recount', 'labelKey' => 'import.stock.recount', 'noteKey' => 'import.stock.recount_note', 'choices' => [], 'ticked' => false, 'answer' => null]], $this->json()['switches'] ?? null);
    }

    /** The other stock keepers hear once that a file counted differences, not once per row (§ 7 2026-10-09 10:40 (10)). */
    public function testAFileTellsTheOtherKeepersOnceForAllItsDifferences(): void
    {
        $this->createUser('keeper@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'keeper');
        $this->signedIn(['stock.read', 'stock.write']);

        $this->import($this->twoCounts());

        $this->assertImportStands();
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM inbox_item WHERE type = 'stock.count_difference'"));
        $told = $this->em()->getConnection()->fetchAllAssociative("SELECT payload FROM inbox_item WHERE type = 'stock.imported'");
        self::assertCount(1, $told, 'the keeper, once; not the person who imported');
        $payload = $told[0]['payload'];
        self::assertIsString($payload);
        $said = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($said);
        self::assertSame(['counted' => 2, 'differences' => 2], array_intersect_key($said, ['counted' => 0, 'differences' => 0]));
    }

    /**
     * A count taking a product below its reorder point tells its keepers, as a sale would. What a file moved is read back
     * for that only where it took some of a product: a file of thousands of rows that only adds read every one of its
     * movements back at its end, the largest part of its memory.
     */
    public function testACountBelowTheReorderPointIsToldAndOnlyWhatFellIsReadBack(): void
    {
        $this->createUser('keeper@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'keeper');
        $this->signedIn(['stock.read', 'stock.write']);
        $now = self::heldNow();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'stock.default_reorder_point_applies', true, $now));
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'stock.default_reorder_point', '50', $now));
        $this->em()->flush();
        $movements = static::getContainer()->get(StockMovementRepository::class);
        $company = $this->company->getId();

        $this->import($this->twoCounts());
        $this->assertImportStands();
        [$added] = $this->runIds();

        self::assertSame([], $movements->ofImportRunWhereAProductFell($added, $company), 'a file that only puts stock in reads nothing back');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM inbox_item WHERE type = 'stock.low'"));

        $this->import(self::HEADER."\nVIS-6X40,,000,,30\nFIL-2,,Z1,,9\n", mode: 'upsert');
        $this->assertImportStands();
        [, $counted] = $this->runIds();

        $fell = array_values(array_filter($movements->ofImportRun($counted, $company), static fn (StockMovement $movement): bool => 'VIS-6X40' === $movement->getProduct()->getReference()));
        self::assertNotSame([], $fell);
        self::assertSame(self::movementIds($fell), self::movementIds($movements->ofImportRunWhereAProductFell($counted, $company)), 'every movement of what fell, in order, and nothing of what was counted up');
        self::assertSame(['counted' => 2, 'differences' => 2], $movements->countsOfImportRun($counted, $company));
        $told = \array_map(Rows::text(...), $this->em()->getConnection()->fetchFirstColumn("SELECT payload->>'reference' FROM inbox_item WHERE type = 'stock.low'"));
        self::assertNotSame([], $told);
        self::assertSame(['VIS-6X40'], array_values(array_unique($told)), '120 counted down to 30 crosses the point of 50; 7.5 counted up to 9 does not');
    }

    /**
     * @param list<StockMovement> $moved
     *
     * @return list<string>
     */
    private static function movementIds(array $moved): array
    {
        return \array_map(static fn (StockMovement $movement): string => $movement->getId()->toRfc4122(), $moved);
    }

    /** @return list<Uuid> the company's import runs, the first first */
    private function runIds(): array
    {
        return \array_map(static fn (mixed $id): Uuid => Uuid::fromString(Rows::text($id)), $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM import_run WHERE company_id = ? ORDER BY id', [$this->company->getId()->toRfc4122()]));
    }

    public function testSomebodyWhoCannotWriteStockIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['stock.read']);

        $this->import($this->twoCounts(), dryRun: true);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnotherCompanysFileIsAnsweredAsAStranger(): void
    {
        $other = $this->createCompany('Ailleurs');
        $this->signedIn(['stock.read', 'stock.write']);

        $this->importFile('/api/companies/'.$other->getId()->toRfc4122().'/import-jobs/opening-stock', 'stock.csv', $this->twoCounts(), ['mode' => 'create', 'dryRun' => '1']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function twoCounts(): string
    {
        return self::HEADER."\nVIS-6X40,,000,,120\nFIL-2,,Z1,,\"7,5\"\n";
    }

    /**
     * @param list<string>          $switches
     * @param array<string, string> $server   such as the `Idempotency-Key` an attempt is sent with again
     */
    private function import(string $contents, string $mode = 'create', bool $dryRun = false, array $switches = [], array $server = []): void
    {
        $this->importFile(
            '/api/companies/'.$this->company->getId()->toRfc4122().'/import-jobs/opening-stock',
            'stock.csv',
            $contents,
            ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0', 'switches' => $switches],
            $server,
        );
    }

    private function secondEstablishment(): Establishment
    {
        $second = Establishment::create($this->company, 'LYON', 'Lyon', false, self::heldNow());
        $this->em()->persist($second);
        $this->em()->flush();

        return $second;
    }

    /**
     * Each rejected row as the screen reads it: its line, the column at fault, the code it translates and its words.
     *
     * @return list<array<int, mixed>>
     */
    private function rejected(): array
    {
        $rows = [];
        foreach ($this->arrayAt($this->json(), 'rejected') as $row) {
            $rows[] = \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [];
        }

        return $rows;
    }

    private function productId(string $reference): Uuid
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['reference' => $reference, 'company' => $this->company->getId()]);
        self::assertInstanceOf(Product::class, $product);

        return $product->getId();
    }

    private function onHand(string $reference, string $locationCode): string
    {
        $sum = $this->em()->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(m.quantity), 0) FROM stock_movement m'
            .' JOIN product p ON p.id = m.product_id JOIN stock_location l ON l.id = m.location_id'
            .' WHERE p.reference = ? AND l.code = ? AND p.company_id = ?',
            [$reference, $locationCode, $this->company->getId()->toRfc4122()],
        );
        self::assertIsNumeric($sum);

        return number_format((float) $sum, 3, '.', '');
    }

    private function movements(): int
    {
        return $this->number('SELECT COUNT(*) FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.company_id = ?', [$this->company->getId()->toRfc4122()]);
    }

    /** @param list<mixed> $parameters */
    private function number(string $sql, array $parameters = []): int
    {
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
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

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('shop@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }
}
