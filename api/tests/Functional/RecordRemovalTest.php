<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Identity\Infrastructure\ApiPlatform\Output\MeFactory;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Records\Application\EndDueRemovals;
use App\Records\Application\ReadRemovals;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordsUndoWindow;
use App\Records\Application\RestoreRecords;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A record nothing names is deleted, kept 24 hours on « Récemment supprimés » and restored from there; one a row still
 * names, through a foreign key or not, is refused, saying what names it. A vendor first.
 */
final class RecordRemovalTest extends ApiTestCase
{
    private Company $company;

    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $product = Product::create($this->company, 'VIS-6', new ProductDetails('Vis 6 mm', null, ProductKind::Goods, '0.500'), $piece, null, [], $now);
        $this->em()->persist($product);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        foreach (['F-001' => 'Sotumag', 'F-002' => 'Visserie du Sud', 'F-003' => 'Quincaillerie Sfax'] as $number => $name) {
            $this->em()->persist(Vendor::create($this->company, $number, new VendorProfile($name), $now));
        }
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testAVendorNothingNamesIsDeletedThenRestoredAsItWas(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $vendor = $this->vendorId('F-001');
        $before = $this->em()->getConnection()->fetchAssociative('SELECT * FROM vendor WHERE id = ?', [$vendor]);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$vendor]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->json();
        self::assertSame(['vendor', 'pending', [['id' => $vendor, 'label' => 'F-001 Sotumag']]], [$removal['subject'], $removal['state'], $removal['items']]);
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT 1 FROM vendor WHERE id = ?', [$vendor]));
        $this->getJson($this->path('vendors/'.$vendor));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson($this->path('record-removals/'.$this->stringAt($removal, 'id').'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame('restored', $this->json()['state']);
        self::assertSame($before, $this->em()->getConnection()->fetchAssociative('SELECT * FROM vendor WHERE id = ?', [$vendor]));
        self::assertSame(['vendor.deleted', 'vendor.restored'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_id = ? AND action IN ('vendor.deleted', 'vendor.restored') ORDER BY action", [$vendor]));
    }

    /**
     * A second « Rétablir » (a double click, a retry after a lost answer) finds the records back already: it says so,
     * never that the day is over, and puts nothing back twice.
     */
    public function testARestoreSentAgainSaysTheRecordsAreBackAlready(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('removal_restored', $this->json()['error']);
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'vendor.restored' AND entity_id = ?", [$this->vendorId('F-001')]));
    }

    /**
     * A movement's foreign key would empty its vendor and let the delete through: the refusal comes before any delete,
     * from the declaration, and leaves the movement naming its vendor.
     */
    public function testAVendorAMovementNamesIsRefusedAndKept(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove', 'stock.read', 'stock.write']);
        $vendor = $this->vendorId('F-002');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->siteId(), 'quantity' => '3', 'vendorId' => $vendor]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$vendor]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'record_used', 'records' => [['id' => $vendor, 'label' => 'F-002 Visserie du Sud', 'uses' => [['table' => 'stock_movement', 'column' => 'vendor_id', 'count' => 1]]]]], $this->json());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_movement WHERE vendor_id = ?', [$vendor]));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE id = ?', [$vendor]));
    }

    /**
     * A configuration link makes the vendor used: a product bought from it and a code of theirs for it each refuse the
     * delete and are counted, so the screen says where to change them first; neither link is cleared.
     */
    public function testAVendorAProductIsBoughtFromIsRefusedNamingWhere(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove', 'product.read', 'product.cost.read']);
        $vendor = $this->vendorId('F-002');
        $connection = $this->em()->getConnection();
        $company = $this->company->getId()->toRfc4122();
        $at = '2026-10-20 08:00:00';
        $connection->insert('product_vendor', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $company, 'product_id' => $this->productId, 'vendor_id' => $vendor, 'created_at' => $at]);
        $connection->insert('product_barcode', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $company, 'product_id' => $this->productId, 'role' => 'supplier', 'code' => 'VDS-0002', 'match_key' => 'VDS-0002', 'quantity' => 1, 'created_at' => $at, 'supplier_id' => $vendor]);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$vendor]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'record_used', 'records' => [['id' => $vendor, 'label' => 'F-002 Visserie du Sud', 'uses' => [
            ['table' => 'product_vendor', 'column' => 'vendor_id', 'count' => 1],
            ['table' => 'product_barcode', 'column' => 'supplier_id', 'count' => 1],
        ]]]], $this->json());
        self::assertSame(1, $connection->fetchOne('SELECT count(*) FROM product_vendor WHERE vendor_id = ?', [$vendor]));
        self::assertSame(1, $connection->fetchOne('SELECT count(*) FROM product_barcode WHERE supplier_id = ?', [$vendor]));
        self::assertSame(1, $connection->fetchOne('SELECT count(*) FROM vendor WHERE id = ?', [$vendor]));
    }

    /** An order names its vendor with no foreign key: only the declaration knows, and the vendor is kept. */
    public function testAVendorAnOrderNamesIsRefusedThoughNoForeignKeyBacksIt(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove', 'purchase.read', 'purchase.write']);
        $vendor = $this->vendorId('F-003');
        $this->postJson($this->path('purchase-orders'), ['vendorId' => $vendor, 'lines' => [['productId' => $this->productId, 'quantity' => '10']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$vendor]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $records = $this->arrayAt($this->json(), 'records');
        self::assertIsArray($records[0] ?? null);
        /** @var array<string, mixed> $record */
        $record = $records[0];
        self::assertSame([['table' => 'purchase_order', 'column' => 'vendor_id', 'count' => 1]], $this->arrayAt($record, 'uses'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE id = ?', [$vendor]));
    }

    /** Several at once go all together, or none goes, the refusal naming only those in use. */
    public function testSeveralGoTogetherOrNoneGoes(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove', 'stock.read', 'stock.write']);
        [$free, $used, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->siteId(), 'quantity' => '1', 'vendorId' => $used]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$free, $used]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([$used], array_column($this->arrayAt($this->json(), 'records'), 'id'));
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor'));

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$free, $other]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['F-001 Sotumag', 'F-003 Quincaillerie Sfax'], array_column($this->arrayAt($this->json(), 'items'), 'label'));
        self::assertSame([$used], $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM vendor'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function withoutRemovingVendors(): iterable
    {
        yield 'a reader' => [['vendor.read']];
        yield 'a writer' => [['vendor.read', 'vendor.write']];
    }

    /**
     * Whoever may not remove vendors meets the 404 a stranger would, a writer of vendors included, for a delete and a merge alike.
     *
     * @param list<string> $granted
     */
    #[DataProvider('withoutRemovingVendors')]
    public function testDeletingAVendorTakesRemovingVendors(array $granted): void
    {
        $this->signedIn($granted);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$this->vendorId('F-001')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $this->vendorId('F-001'), 'ids' => [$this->vendorId('F-002')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('record-merges/preview?subject=vendor&ids[]='.$this->vendorId('F-001').'&ids[]='.$this->vendorId('F-002')));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE merged_into_id IS NOT NULL'));
    }

    /** Taking a delete back is writing the records again: a writer of vendors who may not remove them puts back what another removed. */
    public function testAWriterWhoMayNotRemoveStillPutsBackWhatWasDeleted(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        $this->createUser('writer@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'vendor.read', 'vendor.write'], 'vendor writer');
        $this->login('writer@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame('restored', $this->json()['state']);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE id = ?', [$this->vendorId('F-001')]));
    }

    /** Another company's vendor, an unknown subject and a vendor of a company that keeps none answer as a stranger would. */
    public function testWhatTheCompanyDoesNotHaveIsNotFound(): void
    {
        $other = $this->createCompany('Ailleurs');
        $theirs = Vendor::create($other, 'F-001', new VendorProfile('Autre'), self::heldNow());
        $this->em()->persist($theirs);
        $this->em()->flush();
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$this->vendorId('F-001'), $theirs->getId()->toRfc4122()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path('record-removals'), ['subject' => 'invoice', 'ids' => [$this->vendorId('F-001')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->em()->persist(ModuleState::of($this->em()->find(Company::class, $this->company->getId()) ?? $this->company, 'vendors', false, self::heldNow()));
        $this->em()->flush();
        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$this->vendorId('F-001')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(4, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor'));
    }

    /** A vendor given the number of the one deleted meanwhile stands in its way: the restore says so and changes nothing. */
    public function testARestoreSomethingMadeSinceStandsInTheWayOfIsRefused(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        $this->postJson($this->path('vendors'), ['number' => 'F-001', 'name' => 'Nouveau Sotumag']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('restore_conflict', $this->json()['error']);
        self::assertSame(['Nouveau Sotumag'], $this->em()->getConnection()->fetchFirstColumn("SELECT name FROM vendor WHERE number = 'F-001'"));
        $this->getJson($this->path('record-removals'));
        self::assertSame(['pending'], array_column($this->jsonList(), 'state'));
    }

    /** After 24 hours a delete is final: its copy goes, it leaves the page, and it can no longer be restored. */
    public function testADeleteIsFinalAfterADay(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        $this->getJson($this->path('record-removals'));
        self::assertSame([[$removal, ['F-001 Sotumag']]], \array_map(fn (array $row): array => [$row['id'], array_column($this->arrayAt($row, 'items'), 'label')], $this->jsonList()));

        $this->moveClock('+24 hours +1 minute');
        try {
            // Its day is over before the worker passes: no longer offered, and refused. The session has ended by then,
            // so the use cases answer.
            $company = $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
            self::assertSame([], static::getContainer()->get(ReadRemovals::class)->pending($company, [static::getContainer()->get(RecordCatalogue::class)->subject('vendor')]));
            try {
                static::getContainer()->get(RestoreRecords::class)->handle($company, Uuid::fromString($removal), null);
                self::fail('A delete past its day was restored.');
            } catch (RemovalNoLongerPending) {
            }
            self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM record_removal_row WHERE removal_id = ?', [$removal]));

            static::getContainer()->get(EndDueRemovals::class)->handle();
            static::getContainer()->get(EndDueRemovals::class)->handle();
        } finally {
            $this->clockBack();
        }

        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM record_removal_row'));
        self::assertSame('final', $this->em()->getConnection()->fetchOne('SELECT state FROM record_removal WHERE id = ?', [$removal]));
        $this->getJson($this->path('record-removals'));
        self::assertSame([], $this->jsonList());
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('removal_final', $this->json()['error']);
    }

    /**
     * A company may keep its deletes undoable for less than the operator does (records.undoable_for): the window is the
     * one in force when the record went, so another company keeps the operator's, and one saved above an operator value
     * lowered since reads as the operator's.
     */
    public function testACompanysOwnWindowIsTheOneItsDeleteKeeps(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $this->companyChooses($this->company, 'records.undoable_for', 2);
        $removal = $this->removed('F-001');

        self::assertSame(7_200, $this->em()->getConnection()->fetchOne('SELECT EXTRACT(EPOCH FROM effective_at - removed_at)::int FROM record_removal WHERE id = ?', [$removal]));
        $windows = static::getContainer()->get(RecordsUndoWindow::class);
        self::assertSame(86_400, $windows->seconds($this->createCompany('Globex')), "another company keeps the operator's day");
    }

    /** Every screen says the window the company's deletes keep: the session says it, and hears it change. */
    public function testTheSessionSaysTheCompanysWindow(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $this->getJson('/api/auth/me');
        self::assertSame(86_400, $this->section($this->json(), 'company')['recordsUndoableSeconds']);

        $this->companyChooses($this->company, 'records.undoable_for', 3);
        $this->getJson('/api/auth/me');
        self::assertSame(10_800, $this->section($this->json(), 'company')['recordsUndoableSeconds']);
        self::assertContains('company_setting', MeFactory::CHANGED_BY, 'a session open elsewhere reads the window again');
    }

    /**
     * A role that may delete vendors and not read the company takes its delete back as it made it: the toast's
     * « Annuler » asks what the delete asked, never `company.read`.
     */
    public function testWhoeverMayDeleteMayPutBackWithoutReadingTheCompany(): void
    {
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, ['vendor.read', 'vendor.write', 'vendor.remove'], 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $removal = $this->removed('F-001');

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame('restored', $this->json()['state']);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE number = ?', ['F-001']));
    }

    /**
     * Writing something the bin may hold reaches the restore, never another subject's delete: whoever writes customers
     * and not vendors meets the 404 a stranger would on a vendor's, which stays pending.
     */
    public function testWritingAnotherSubjectPutsNothingBack(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        $this->createUser('counter@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['customer.read', 'customer.write'], 'counter');
        $this->login('counter@twes.local', 'password-1234');

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('pending', $this->em()->getConnection()->fetchOne('SELECT state FROM record_removal WHERE id = ?', [$removal]));
    }

    /** The page lists only what the person may write: a removal of vendors stays out of reach of whoever may not. */
    public function testThePageShowsOnlyWhatThePersonMayRestore(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'vendor.remove']);
        $removal = $this->removed('F-001');
        // The kernel rebooted with the request: the company is found again.
        $this->createUser('reader@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'vendor.read'], 'reader');
        $this->login('reader@twes.local', 'password-1234');

        $this->getJson($this->path('record-removals'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList());
        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('pending', $this->em()->getConnection()->fetchOne('SELECT state FROM record_removal WHERE id = ?', [$removal]));
    }

    private function removed(string $number): string
    {
        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$this->vendorId($number)]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function vendorId(string $number): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM vendor WHERE number = ? AND company_id = ?', [$number, $this->company->getId()->toRfc4122()]);
        self::assertIsString($id);

        return $id;
    }

    private function siteId(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('shop@twes.local', 'password-1234', $this->company, ['company.read', ...$permissions], 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
