<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\ImportExport\Application\Undo\RestoreUndoneImport;
use App\ImportExport\Infrastructure\Scheduler\ForgetImportChangesEveryHour;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Products\Application\BarcodeInput;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Annuler cet import »: what an import created that nothing uses yet goes, the way a delete takes it, and what it
 * keeps is said; the stock it moved is taken back where nothing came to stand on it since; a day, once, with the proof.
 */
final class ImportUndoTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('H87', $this->company->getId());
        self::assertNotNull($unit);
        $now = self::heldNow();
        $product = Product::create($this->company, 'P-OLD', new ProductDetails('Marteau', null, ProductKind::Goods, '12.000'), $unit, null, [$this->taxId('TVA19')], $now);
        $this->em()->persist($product);
        foreach (['F-001' => 'Sotumag', 'F-002' => 'Quincaillerie Sfax'] as $number => $name) {
            $this->em()->persist(Vendor::create($this->company, $number, new VendorProfile($name), $now));
        }
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testWhatNothingUsesGoesWhatSomethingUsesIsKeptAndSaidAndTheBinPutsItBack(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'quote.read', 'quote.write', 'product.read']);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\nCLI-0002,Sonia Ben Ali\nCLI-0003,Atlas Bois\n");
        $this->postJson($this->path('quotes'), ['customerId' => $this->customerId('CLI-0002'), 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame(['CLI-0001 Carthage Conseil', 'CLI-0003 Atlas Bois'], array_column($this->arrayAt($answer, 'removed'), 'label'));
        self::assertSame([['label' => 'CLI-0002 Sonia Ben Ali', 'uses' => [['table' => 'quote', 'column' => 'customer_id', 'count' => 1]]]], $this->fields($this->arrayAt($answer, 'kept'), 'label', 'uses'));
        self::assertSame(['CLI-0002'], $this->customerNumbers());
        self::assertSame('import', $this->em()->getConnection()->fetchOne('SELECT kind FROM record_removal WHERE id = ?', [$this->stringAt($answer, 'removal')]));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'import.undone' AND entity_id = ?", [$run]));

        $this->getJson($this->path('import-runs'));
        self::assertResponseIsSuccessful();
        [$listed] = $this->jsonList();
        self::assertSame([$run, 'customers', 3, 0], [$listed['id'], $listed['subject'], $listed['created'], $listed['updated']]);
        self::assertSame('Shop', $listed['by'], 'the list names who ran the import');
        self::assertNotNull($listed['undoneAt']);

        // Once is enough: the next undo is refused.
        $this->undo($run);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_undone', $this->json()['error']);

        // « Récemment supprimés » puts it back, and the import reads as never undone.
        $this->queueJob($this->path('record-removals/'.$this->stringAt($answer, 'removal').'/restore-job'));
        $this->assertImportStands();
        self::assertSame(['CLI-0001', 'CLI-0002', 'CLI-0003'], $this->customerNumbers());
        $this->getJson($this->path('import-runs'));
        self::assertNull($this->jsonList()[0]['undoneAt']);
    }

    public function testAnUndoTakesTheProofGivenAgainAndTheSubjectsWriteRight(): void
    {
        $this->signedIn(['customer.read', 'customer.write'], prove: false);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");

        $this->queueJob($this->path('import-runs/'.$run.'/undo-job'));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error']);
        self::assertSame(['CLI-0001'], $this->customerNumbers());

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('reader@twes.local', self::PASSWORD, $company, ['company.read', 'customer.read'], 'reader');
        $this->login('reader@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        // Whoever may not write the subject meets the 404 a stranger does, as every delete answers.
        $this->queueJob($this->path('import-runs/'.$run.'/undo-job'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('import-runs'));
        self::assertSame([], $this->jsonList(), 'an import into a subject the person may not write is not listed');
        self::assertSame(['CLI-0001'], $this->customerNumbers());
    }

    /**
     * What an import's undo took comes back whole on the import worker, never inside the bin's own restore request, which
     * answers it as a stranger's delete and puts nothing back.
     */
    public function testTheBinsOwnRestoreLeavesAnImportsUndoToTheWorker(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");
        $this->undo($run);
        $this->assertImportStands();
        $removal = $this->stringAt($this->json(), 'removal');

        $this->postJson($this->path('record-removals/'.$removal.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame([], $this->customerNumbers());

        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));

        $this->assertImportStands();
        self::assertSame(['CLI-0001'], $this->customerNumbers());
    }

    #[DataProvider('proofOrNone')]
    public function testAnImportIsUndoneOnlyWithinItsDay(bool $proved): void
    {
        $this->signedIn(['customer.read', 'customer.write'], $proved);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");

        // The import made a day and a minute ago; the session stays as it is.
        $this->em()->getConnection()->executeStatement("UPDATE import_run SET at = at - INTERVAL '24 hours 1 minute', undoable_until = undoable_until - INTERVAL '24 hours 1 minute' WHERE id = ?", [$run]);
        $this->undo($run);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_final', $this->json()['error']);
        self::assertSame(['CLI-0001'], $this->customerNumbers());
    }

    /**
     * An import keeps the window in force when it ran (records.undoable_for), as a delete does: a company choosing
     * another one afterwards moves no undo already offered.
     */
    public function testAnImportKeepsTheWindowItRanWith(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->companyChooses($this->company, 'records.undoable_for', 2);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");
        $this->companyChooses($this->company, 'records.undoable_for', 24);

        self::assertSame(7_200, $this->em()->getConnection()->fetchOne('SELECT EXTRACT(EPOCH FROM undoable_until - at)::int FROM import_run WHERE id = ?', [$run]));
        $this->getJson($this->path('import-runs'));
        [$listed] = $this->jsonList();
        $at = new \DateTimeImmutable($this->stringAt($listed, 'at'));
        self::assertSame(7_200, (new \DateTimeImmutable($this->stringAt($listed, 'undoableUntil')))->getTimestamp() - $at->getTimestamp(), 'the list offers the undo until the window it ran with ends');

        $this->em()->getConnection()->executeStatement("UPDATE import_run SET at = at - INTERVAL '2 hours 1 minute', undoable_until = undoable_until - INTERVAL '2 hours 1 minute' WHERE id = ?", [$run]);
        $this->undo($run);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_final', $this->json()['error']);
    }

    /** An import run before the window was kept with it reads the operator's day. */
    public function testAnImportRunBeforeItsWindowWasKeptReadsTheOperatorsDay(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");
        $this->em()->getConnection()->executeStatement("UPDATE import_run SET undoable_until = NULL, at = at - INTERVAL '23 hours' WHERE id = ?", [$run]);
        $this->getJson($this->path('import-runs'));
        [$listed] = $this->jsonList();
        self::assertSame(86_400, (new \DateTimeImmutable($this->stringAt($listed, 'undoableUntil')))->getTimestamp() - (new \DateTimeImmutable($this->stringAt($listed, 'at')))->getTimestamp());

        $this->em()->getConnection()->executeStatement("UPDATE import_run SET at = at - INTERVAL '1 hour 1 minute' WHERE id = ?", [$run]);
        $this->undo($run);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_final', $this->json()['error']);
    }

    #[DataProvider('proofOrNone')]
    public function testAnotherCompanysImportIsNotFound(bool $proved): void
    {
        $this->signedIn(['customer.read', 'customer.write'], $proved);

        $this->undo(Uuid::v7()->toRfc4122());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A product the file created goes with the stock the file gave it; the stock it added to a product already there is
     * taken back by a movement of its own, which the bin's restore takes back again.
     */
    public function testAProductGoesWithItsStockAndStockAddedToAProductAlreadyThereIsTakenBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        self::assertSame(['3.000', '5.000'], [$this->onHand('P-OLD'), $this->onHand('VIS-NEW')]);

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame(['VIS-NEW Vis neuve'], array_column($this->arrayAt($answer, 'removed'), 'label'));
        self::assertSame([], $this->arrayAt($answer, 'kept'));
        self::assertSame(1, $answer['updated'], 'the product the file changed stays as it was changed');
        self::assertSame([['reference' => 'P-OLD', 'quantity' => '3']], $this->fields($this->arrayAt($answer, 'stockTakenBack'), 'reference', 'quantity'));
        self::assertSame([], $this->arrayAt($answer, 'stockKept'));
        self::assertSame(['P-OLD'], $this->productReferences());
        self::assertSame('0.000', $this->onHand('P-OLD'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', ['VIS-NEW']));
        self::assertSame('0.0000000', $this->value('P-OLD'), 'what came in leaves at what it came in at');
        self::assertSame(['4.0000000'], $this->em()->getConnection()->fetchFirstColumn('SELECT DISTINCT m.unit_cost::numeric(20,7)::text FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', ['P-OLD']), 'the reversal leaves at the cost the goods came in at');

        $this->queueJob($this->path('record-removals/'.$this->stringAt($answer, 'removal').'/restore-job'));

        $this->assertImportStands();
        self::assertSame(['P-OLD', 'VIS-NEW'], $this->productReferences());
        self::assertSame(['3.000', '5.000'], [$this->onHand('P-OLD'), $this->onHand('VIS-NEW')]);
    }

    /** A count taken after the undo stands on what it took back: the bin refuses to restore it, and nothing comes back. */
    public function testACountSinceTheUndoRefusesTheRestore(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        $this->undo($run);
        $this->assertImportStands();
        $removal = $this->stringAt($this->json(), 'removal');
        $place = $this->em()->getConnection()->fetchOne('SELECT m.location_id FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ? LIMIT 1', ['P-OLD']);
        self::assertIsString($place);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(KeepStock::class)->count($company, Uuid::fromString($this->productId), Uuid::fromString($place), '2', null);

        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));

        $this->assertImportStopped();
        self::assertSame(['restore_stock_stands', [['reference' => 'P-OLD', 'location' => '000', 'reason' => 'counted_since']]], [$this->json()['error'], $this->json()['stands']]);
        self::assertSame(['P-OLD'], $this->productReferences());
        self::assertSame('2.000', $this->onHand('P-OLD'));
        $this->getJson($this->path('import-runs'));
        self::assertNotNull($this->jsonList()[0]['undoneAt'], 'the import stays taken back');
    }

    /**
     * Goods received since at another cost move the average away from what the file brought them in at: the undo takes
     * them back at their own cost, so what stays is valued at what it came in at.
     */
    public function testStockIsTakenBackAtTheCostItCameInAtNotTheAverage(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        $place = $this->em()->getConnection()->fetchOne('SELECT m.location_id FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ? LIMIT 1', ['P-OLD']);
        self::assertIsString($place);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(KeepStock::class)->receive($company, Uuid::fromString($this->productId), Uuid::fromString($place), '2', null, unitCost: '10');
        self::assertSame('32.0000000', $this->value('P-OLD'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame('2.000', $this->onHand('P-OLD'));
        self::assertSame('20.0000000', $this->value('P-OLD'), 'the goods received since stay at their own cost');
    }

    /**
     * What an import brought and its undo took back was neither received nor counted, whichever of the two the file did;
     * put back by the bin, it was; and the cost typed last is that of a receipt still standing.
     */
    public function testTheReportAndTheLastCostReadAnImportTakenBackAsNeverReceived(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        $this->moveClock('+1 minute');
        $received = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,900,100\n", 'upsert');
        self::assertSame(['103.000', '0.000', '103.000', '900.0000'], $this->receivedCountedClosingAndLastCost());

        $this->undo($received);
        $this->assertImportStands();
        $removal = $this->stringAt($this->json(), 'removal');
        self::assertSame(['3.000', '0.000', '3.000', '4.0000'], $this->receivedCountedClosingAndLastCost(), 'the receipt taken back was not received');

        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));
        $this->assertImportStands();
        self::assertSame(['103.000', '0.000', '103.000', '900.0000'], $this->receivedCountedClosingAndLastCost(), 'put back, it was');

        $this->undo($received);
        $this->assertImportStands();
        self::assertSame(['3.000', '0.000', '3.000', '4.0000'], $this->receivedCountedClosingAndLastCost(), 'and taken back again, it was not');

        $counted = $this->imported('opening-stock', "reference,stock_count\nP-OLD,1\n", 'upsert', switches: ['recount']);
        self::assertSame(['3.000', '-2.000', '1.000', '4.0000'], $this->receivedCountedClosingAndLastCost());
        $this->undo($counted);
        $this->assertImportStands();
        self::assertSame(['3.000', '0.000', '3.000', '4.0000'], $this->receivedCountedClosingAndLastCost(), 'the count taken back corrected nothing');
    }

    /** Goods that went out since, or a count since, stand on the stock the file brought: it stays, and why is said. */
    public function testStockSomethingStandsOnSinceIsKeptAndSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('opening-stock', "reference,stock_add\nP-OLD,5\n");
        $place = $this->em()->getConnection()->fetchOne('SELECT location_id FROM stock_movement LIMIT 1');
        self::assertIsString($place);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(KeepStock::class)->writeOff($company, Uuid::fromString($this->productId), Uuid::fromString($place), '4', StockLossReason::Broken, null, null);

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertNull($answer['removal'], 'an opening stock creates no record: nothing goes to the bin');
        self::assertSame([], $this->arrayAt($answer, 'stockTakenBack'));
        self::assertSame([['reference' => 'P-OLD', 'reason' => 'below_zero']], $this->fields($this->arrayAt($answer, 'stockKept'), 'reference', 'reason'));
        self::assertSame('1.000', $this->onHand('P-OLD'));
    }

    /**
     * A product the file counted down, merged away since: its stock went to the product kept, so that part stays and is
     * said, and the rest of the file is still taken back.
     */
    public function testStockOfAProductMergedAwaySinceIsKeptAndTheRestIsTakenBack(): void
    {
        [$run, $other] = $this->countedThenMerged();

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame([['reference' => 'P-OLD', 'reason' => 'product_merged']], $this->fields($this->arrayAt($answer, 'stockKept'), 'reference', 'reason'));
        self::assertSame(['P-SEC'], array_column($this->arrayAt($answer, 'stockTakenBack'), 'reference'));
        self::assertSame(['0.000', '4.000', '2.000'], [$this->onHand('P-OLD'), $this->onHand('P-SEC'), $this->onHand($other)]);
    }

    /** The other way round: merged after the undo, the product takes no stock back, so the bin says why and restores nothing. */
    public function testAProductMergedAwaySinceTheUndoRefusesTheRestore(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.remove', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nP-SEC,Vis,H87,1,0.2,\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        $this->undo($run);
        $this->assertImportStands();
        $removal = $this->stringAt($this->json(), 'removal');
        $this->postJson($this->path('products'), $this->product('P-KEPT'));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->stringAt($this->json(), 'id'), 'ids' => [$this->productId]]);
        self::assertResponseIsSuccessful();

        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));

        $this->assertImportStopped();
        self::assertSame(['restore_stock_stands', [['reference' => 'P-OLD', 'location' => '000', 'reason' => 'product_merged']]], [$this->json()['error'], $this->json()['stands']]);
        self::assertSame('0.000', $this->onHand('P-OLD'));
    }

    /**
     * Goods a file received moved their product's cost, as any receipt does where the company chose so: taking the goods
     * back leaves that cost, and the undo names the product, without the figure, which not everybody may read.
     */
    public function testTheCostAFileMovedStaysAndIsSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.cost_on_receive', 'last', self::heldNow()));
        $this->em()->flush();
        $run = $this->imported('opening-stock', "reference,stock_add,unit_cost\nP-OLD,5,12000\n");
        self::assertSame('12000.0000', $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE reference = ?', ['P-OLD']));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['P-OLD'], array_column($this->arrayAt($this->json(), 'stockTakenBack'), 'reference'));
        self::assertSame(['P-OLD'], $this->json()['costsKept'] ?? null);
        self::assertSame('12000.0000', $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE reference = ?', ['P-OLD']));
        // The same undo, on a file that moved no cost, names nobody.
        $this->em()->getConnection()->executeStatement("UPDATE setting SET value = '\"manual\"' WHERE key = 'stock.cost_on_receive'");
        $quiet = $this->imported('opening-stock', "reference,stock_add,unit_cost\nP-OLD,5,9000\n", 'upsert');
        $this->undo($quiet);
        $this->assertImportStands();
        self::assertSame([], $this->json()['costsKept'] ?? null);
    }

    /**
     * A company may have such an undo refused whole rather than keep part of the stock (import.undo_stock_conflict): it
     * names each product and place standing in its way, and nothing is taken back.
     */
    public function testACompanyMayRefuseAnUndoWhoseStockSomethingStandsOn(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('opening-stock', "reference,stock_add\nP-OLD,5\n");
        $place = $this->em()->getConnection()->fetchOne('SELECT location_id FROM stock_movement LIMIT 1');
        self::assertIsString($place);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(KeepStock::class)->writeOff($company, Uuid::fromString($this->productId), Uuid::fromString($place), '4', StockLossReason::Broken, null, null);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'import.undo_stock_conflict', 'refuse', self::heldNow()));
        $this->em()->flush();

        $this->undo($run);

        $this->assertImportStopped();
        self::assertSame('import_stock_stands', $this->json()['error'] ?? null);
        self::assertSame([['reference' => 'P-OLD', 'reason' => 'below_zero']], $this->fields($this->arrayAt($this->json(), 'stands'), 'reference', 'reason'));
        self::assertSame('1.000', $this->onHand('P-OLD'));
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM import_run WHERE undone_at IS NOT NULL'), 'the import stays undoable');
    }

    public function testAnOpeningStockIsTakenBackWhereNothingMovedSince(): void
    {
        $this->signedIn(['product.read', 'stock.read', 'stock.write']);
        $run = $this->imported('opening-stock', "reference,stock_add\nP-OLD,5\n");

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['P-OLD'], array_column($this->arrayAt($this->json(), 'stockTakenBack'), 'reference'));
        self::assertSame('0.000', $this->onHand('P-OLD'));

        // Taken back, the same file is no longer one already imported.
        $this->import('opening-stock', "reference,stock_add\nP-OLD,5\n", 'create', dryRun: true);
        self::assertNull($this->json()['alreadyImportedAt']);
    }

    /** A link the file added goes back off its product, with the vendor's own code the file wrote for it. */
    public function testTheLinksAFileAddedGoWithTheCodesItWrote(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,\nP-OLD,F-002,QS-12\n");
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-OLD'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->vendorsOf('P-OLD'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM product_barcode WHERE code = 'QS-12'"));
    }

    /** A vendor given a code of the product since the file linked it stands on that link: it stays, and why is said. */
    public function testALinkWhoseVendorHoldsACodeSinceIsKeptAndSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,\nP-OLD,F-002,\n");
        $vendor = $this->em()->getConnection()->fetchOne('SELECT id FROM vendor WHERE number = ?', ['F-001']);
        self::assertIsString($vendor);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ManageProducts::class)->replaceBarcodes($company, Uuid::fromString($this->productId), [new BarcodeInput(BarcodeRole::Supplier->value, 'SOT-77', 1, Uuid::fromString($vendor))], null);

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['label' => 'P-OLD F-001', 'reason' => 'vendor_has_code']], $this->fields($this->arrayAt($this->json(), 'rowsKept'), 'label', 'reason'));
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'), 'the link the code stands on stays, the other goes');
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM product_barcode WHERE code = 'SOT-77'"));
    }

    /**
     * A file that replaced a product's vendors is taken back whole: the links it added go, and the vendors it dropped come
     * back with the codes they held.
     */
    public function testAReplaceTakenBackPutsBackTheVendorsItDroppedWithTheirCodes(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,\n", 'upsert', ['mode' => 'replace']);
        self::assertSame(['F-002'], $this->vendorsOf('P-OLD'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM product_barcode WHERE code = 'SF-1'"));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->arrayAt($this->json(), 'rowsKept'));
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
        self::assertSame(['F-001'], self::strings($this->em()->getConnection()->fetchFirstColumn("SELECT v.number FROM product_barcode b JOIN vendor v ON v.id = b.supplier_id WHERE b.code = 'SF-1'")));
    }

    /** A dropped vendor's code another product holds since is not taken from it: the link comes back, and the code is said. */
    public function testADroppedCodeHeldElsewhereSinceIsKeptThereAndSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,\n", 'upsert', ['mode' => 'replace']);
        $this->imported('products', "reference,name,unit_code,unit_price_net\nP-NEW,Tenaille,H87,9\n");
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-NEW,F-001,SF-1\n");

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['label' => 'P-OLD F-001 SF-1', 'reason' => 'barcode_taken']], $this->fields($this->arrayAt($this->json(), 'rowsKept'), 'label', 'reason'));
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
        self::assertSame(['P-NEW'], self::strings($this->em()->getConnection()->fetchFirstColumn("SELECT p.reference FROM product_barcode b JOIN product p ON p.id = b.product_id WHERE b.code = 'SF-1'")));
    }

    /** A vendor linked again since the replace, with its code, is put back once: never a second link or a second code. */
    public function testAVendorLinkedAgainSinceIsPutBackOnce(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,\n", 'upsert', ['mode' => 'replace']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->arrayAt($this->json(), 'rowsKept'));
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM product_barcode WHERE code = 'SF-1'"));
    }

    /** @return iterable<string, array{list<string>}> the vendors the product is bought from before the file */
    public static function boughtFromBefore(): iterable
    {
        yield 'a vendor linked already' => [['F-001', 'F-002']];
        yield 'a vendor the row links too' => [['F-001']];
    }

    /**
     * A vendor's code a file gave another vendor goes back to the one that held it, and the link the file added with it goes.
     *
     * @param list<string> $before
     */
    #[DataProvider('boughtFromBefore')]
    public function testACodeAFileMovedToAnotherVendorGoesBackToTheOneThatHeldIt(array $before): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n".(\in_array('F-002', $before, true) ? "P-OLD,F-002,\n" : ''));
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,SF-1\n", 'upsert');
        self::assertSame(['F-002'], $this->holdersOf('SF-1'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->arrayAt($this->json(), 'rowsKept'));
        self::assertSame(['F-001'], $this->holdersOf('SF-1'));
        self::assertSame($before, $this->vendorsOf('P-OLD'));
    }

    /** Two rows moving one code there and back leave it where it was, and so does taking them back. */
    public function testACodeMovedThereAndBackByAFileStaysWhereItWas(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\nP-OLD,F-002,\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,SF-1\nP-OLD,F-001,SF-1\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->arrayAt($this->json(), 'rowsKept'));
        self::assertSame(['F-001'], $this->holdersOf('SF-1'));
    }

    /** A code taken off since the file stays off and is said; one given back by hand is where it goes already. */
    public function testAMovedCodeChangedSinceStaysAsItWasSetAndIsSaid(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\nP-OLD,F-002,SF-2\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,SF-1\nP-OLD,F-001,SF-2\n", 'upsert');
        // SF-1 given back by hand since, SF-2 taken off.
        $this->codesOf([['supplier', 'SF-1', 1, 'F-001']]);

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['label' => 'P-OLD F-002 SF-2', 'reason' => 'code_changed']], $this->fields($this->arrayAt($this->json(), 'rowsKept'), 'label', 'reason'));
        self::assertSame([['F-001'], []], [$this->holdersOf('SF-1'), $this->holdersOf('SF-2')]);
    }

    /** @return list<string> the numbers of the vendors holding a code */
    private function holdersOf(string $code): array
    {
        return self::strings($this->em()->getConnection()->fetchFirstColumn('SELECT v.number FROM product_barcode b JOIN vendor v ON v.id = b.supplier_id WHERE b.code = ? ORDER BY v.number', [$code]));
    }

    /**
     * An undone replace leaves nothing in the bin (its links are no records the bin keeps) and stays undone: a second undo
     * is refused, so the vendors it put back are never put back twice.
     */
    public function testAnUndoneReplaceIsUndoneOnce(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-001,SF-1\n");
        $run = $this->imported('product-vendors', "product_reference,vendor_number,vendor_code\nP-OLD,F-002,\n", 'upsert', ['mode' => 'replace']);
        $this->undo($run);
        $this->assertImportStands();
        self::assertNull($this->json()['removal'] ?? null);

        // Said before any proof: a new sign-in carries none, and nobody proves who they are only to be told no.
        $this->client->getCookieJar()->clear();
        $this->login('shop@twes.local', self::PASSWORD);
        $this->undo($run);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_undone', $this->json()['error']);
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM product_barcode WHERE code = 'SF-1'"));
    }

    public function testWhatAFileChangedIsPutBackAndACellItFilledIsEmptiedAgain(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name,email\nCLI-0001,Carthage,contact@carthage.tn\n");
        $run = $this->imported('customers', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.tn\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame(['CLI-0001 Carthage Conseil'], $this->arrayAt($answer, 'changesPutBack'));
        self::assertSame([], $this->arrayAt($answer, 'changesKept'));
        // The cell the file left blank was never its to change: the e-mail stays.
        self::assertSame(['Carthage', null, 'contact@carthage.tn'], $this->customerCells('CLI-0001', 'name', 'website', 'email'));
    }

    public function testAFieldChangedSinceIsKeptAndSaidAndTheRestIsPutBack(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\n");
        $run = $this->imported('customers', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.tn\n", 'upsert');
        $this->imported('customers', "number,name\nCLI-0001,Carthage SARL\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame(['CLI-0001 Carthage SARL'], $this->arrayAt($answer, 'changesPutBack'));
        self::assertSame([['label' => 'CLI-0001 Carthage SARL', 'column' => 'name', 'reason' => 'changed_since']], $this->fields($this->arrayAt($answer, 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame(['Carthage SARL', null], $this->customerCells('CLI-0001', 'name', 'website'));
    }

    public function testARecordGoneSinceIsSaidAndNeverMadeAgain(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'customer.remove']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\nCLI-0002,Atlas Bois\n");
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n", 'upsert');
        $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => [$this->customerId('CLI-0001')]]);
        self::assertResponseIsSuccessful();

        $this->undo($run);

        $this->assertImportStands();
        $answer = $this->json();
        self::assertSame([], $this->arrayAt($answer, 'changesPutBack'));
        self::assertSame([['label' => 'CLI-0001', 'column' => null, 'reason' => 'gone']], $this->fields($this->arrayAt($answer, 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame(['CLI-0002'], $this->customerNumbers());
    }

    public function testTheBinPutsBackWhatTheUndoPutBackAsTheFileHadIt(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\n");
        $run = $this->imported('customers', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.tn\nCLI-0002,Atlas Bois,\n", 'upsert');
        $this->undo($run);
        $this->assertImportStands();
        self::assertSame(['Carthage', null], $this->customerCells('CLI-0001', 'name', 'website'));

        $this->queueJob($this->path('record-removals/'.$this->stringAt($this->json(), 'removal').'/restore-job'));

        $this->assertImportStands();
        self::assertSame(['CLI-0001', 'CLI-0002'], $this->customerNumbers());
        self::assertSame(['Carthage Conseil', 'https://carthage.tn'], $this->customerCells('CLI-0001', 'name', 'website'));
        self::assertSame([], $this->effects(RestoreUndoneImport::CHANGES_KEPT));
    }

    /** A cell someone changed between the undo and the restore stays theirs, and the restore says how many it left. */
    public function testTheBinsRestoreKeepsACellChangedSinceTheUndoAndSaysIt(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\n");
        $run = $this->imported('customers', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.tn\nCLI-0002,Atlas Bois,\n", 'upsert');
        $this->undo($run);
        $this->assertImportStands();
        $removal = $this->stringAt($this->json(), 'removal');
        $this->em()->getConnection()->executeStatement("UPDATE customer SET name = 'Carthage Export' WHERE number = 'CLI-0001'");

        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));

        $this->assertImportStands();
        self::assertSame(['Carthage Export', 'https://carthage.tn'], $this->customerCells('CLI-0001', 'name', 'website'));
        self::assertSame([['kind' => RestoreUndoneImport::CHANGES_KEPT, 'id' => $run, 'params' => ['count' => 1]]], $this->effects(RestoreUndoneImport::CHANGES_KEPT));
    }

    public function testAVendorsBankDetailsAndNumbersAreWrittenBackAsTheyWere(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->imported('vendors', "number,name,city,payment_terms_days\nFRN-0001,Aciers du Sud,Megrine,30\n");
        $run = $this->imported('vendors', "number,name,iban,payment_terms_days,city\nFRN-0001,Aciers du Sud SARL,TN5910006035183598478831,60,Rades\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['FRN-0001 Aciers du Sud SARL'], $this->arrayAt($this->json(), 'changesPutBack'));
        self::assertSame([], $this->arrayAt($this->json(), 'changesKept'));
        $row = $this->em()->getConnection()->fetchAssociative("SELECT name, iban, payment_terms_days, address_city AS city FROM vendor WHERE number = 'FRN-0001'");
        self::assertSame(['name' => 'Aciers du Sud', 'iban' => null, 'payment_terms_days' => 30, 'city' => 'Megrine'], $row);
    }

    public function testACategoryIsPutBackUnderNoneAsItWas(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->imported('product-categories', "name\nQuincaillerie\nVisserie\n");
        $run = $this->imported('product-categories', "name,parent\nVisserie,Quincaillerie\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['Visserie'], $this->arrayAt($this->json(), 'changesPutBack'));
        self::assertNull($this->em()->getConnection()->fetchOne("SELECT parent_id FROM product_category WHERE name = 'Visserie'"));
    }

    public function testAProductsNamePriceCostAndCodeAreWrittenBackAsTheyWere(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $run = $this->imported('products', "reference,name,unit_price_net,cost_price,barcode,description\nP-OLD,Marteau XL,15,5,6191234567897,Lourd\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['P-OLD Marteau XL'], $this->arrayAt($this->json(), 'changesPutBack'));
        self::assertSame([], $this->arrayAt($this->json(), 'changesKept'));
        $row = $this->em()->getConnection()->fetchAssociative('SELECT name, unit_price_net, cost_price, description FROM product WHERE id = ?', [$this->productId]);
        self::assertSame(['name' => 'Marteau', 'unit_price_net' => '12.0000', 'cost_price' => null, 'description' => null], $row);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM product_barcode WHERE product_id = ?', [$this->productId]));
    }

    /**
     * A cost put back is no cost moving under its price: the product reads as it did before the file, with no margin to
     * review, whether the file named its price or not. Restored, the file's cost is one its price was not set against.
     */
    public function testACostPutBackLeavesNoMarginToReview(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $costs = 'UPDATE product SET cost_price = 1000, unit_price_net = 1250 WHERE id = ?';
        $this->em()->getConnection()->executeStatement($costs, [$this->productId]);
        $this->undo($this->imported('products', "reference,name,unit_price_net,cost_price\nP-OLD,Marteau,1250,1100\n", 'upsert'));
        $this->assertImportStands();
        self::assertSame(['1000.0000', '1250.0000', null], $this->productCells('cost_price', 'unit_price_net', 'price_review_cost'));

        $run = $this->imported('products', "reference,name,unit_price_net,cost_price\nP-OLD,Marteau,,1100\nP-NEW,Clou,3,2\n", 'upsert');
        self::assertSame(['1100.0000', '1000.0000'], $this->productCells('cost_price', 'price_review_cost'));
        $this->undo($run);
        $this->assertImportStands();
        self::assertSame(['1000.0000', '1250.0000', null], $this->productCells('cost_price', 'unit_price_net', 'price_review_cost'));
        $this->queueJob($this->path('record-removals/'.$this->stringAt($this->json(), 'removal').'/restore-job'));
        $this->assertImportStands();
        self::assertSame(['1100.0000', '1250.0000', '1000.0000'], $this->productCells('cost_price', 'unit_price_net', 'price_review_cost'));
    }

    /** Where prices follow their cost, an undo and its restore put back the price the file moved, and never move one typed since. */
    public function testACostPutBackMovesNoPriceTypedSince(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->companyChooses($this->company, 'article.price_on_cost_change', 'follow');
        $this->em()->getConnection()->executeStatement('UPDATE product SET cost_price = 1000, unit_price_net = 1250.1234 WHERE id = ?', [$this->productId]);
        $file = "reference,name,unit_price_net,cost_price\nP-OLD,Marteau,,1100\nP-NEW,Clou,3,2\n";
        $run = $this->imported('products', $file, 'upsert');
        self::assertSame(['1100.0000', '1375.1360'], $this->productCells('cost_price', 'unit_price_net'));
        $this->undo($run);
        $this->assertImportStands();
        self::assertSame(['1000.0000', '1250.1234', null], $this->productCells('cost_price', 'unit_price_net', 'price_review_cost'));

        $run = $this->imported('products', $file, 'upsert');
        $typed = 'UPDATE product SET unit_price_net = ?, price_followed_from = NULL, price_followed_cost = NULL WHERE id = ?';
        $this->em()->getConnection()->executeStatement($typed, ['1400', $this->productId]);
        $this->undo($run);
        $this->assertImportStands();
        self::assertSame(['1000.0000', '1400.0000'], $this->productCells('cost_price', 'unit_price_net'), 'a price typed since the file');
        $removal = $this->stringAt($this->json(), 'removal');
        $this->queueJob($this->path('record-removals/'.$removal.'/restore-job'));
        $this->assertImportStands();
        self::assertSame(['1100.0000', '1400.0000', '1000.0000'], $this->productCells('cost_price', 'unit_price_net', 'price_review_cost'), 'the restore offers its margin for review');
    }

    /**
     * A file writes one of the codes of each kind a product holds: taken back, that one goes, and every code the product
     * held before or was given since stays, with the vendors it is bought from.
     */
    public function testOnlyTheCodesAFileGaveAreTakenBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '3017620422003', 1, null], ['unit', '6191234567897', 1, null], ['pack', '16191234567894', 12, null], ['supplier', 'SOT-1', 1, 'F-001']]);
        $held = $this->codes();
        $run = $this->imported('products', "reference,name,barcode,pack_barcode,pack_quantity,supplier_number,supplier_code\nP-OLD,Marteau,8000000000019,13017620422000,24,F-002,QS-12\n", 'upsert');
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-OLD'));
        // Given since, by a person: neither the file's nor its undo's.
        $this->codesOf([['unit', '6191234567897', 1, null], ['unit', '8000000000019', 1, null], ['pack', '16191234567894', 12, null], ['pack', '13017620422000', 24, null], ['pack', 'LOT-6', 6, null], ['supplier', 'SOT-1', 1, 'F-001'], ['supplier', 'QS-12', 1, 'F-002']]);

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['P-OLD Marteau'], [], []], [$this->json()['changesPutBack'], $this->json()['changesKept'], $this->json()['rowsKept']]);
        self::assertSame([$held[0], $held[1], $held[2], ['pack', 'LOT-6', 6, null], $held[3]], $this->codes());
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
    }

    /** What a file changed of a code the product held goes back on that code: how many a pack holds, and whose it is. */
    public function testWhatAFileChangedOfACodeGoesBackOnThatCode(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['pack', '13017620422000', 6, null], ['pack', '16191234567894', 12, null], ['supplier', 'AAA-1', 1, 'F-001'], ['supplier', 'SOT-1', 1, 'F-001']]);
        $held = $this->codes();
        $run = $this->imported('products', "reference,name,pack_barcode,pack_quantity,supplier_number,supplier_code\nP-OLD,Marteau,16191234567894,24,F-002,SOT-1\n", 'upsert');
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-OLD'));
        self::assertNotSame($held, $this->codes());

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['P-OLD Marteau'], [], []], [$this->json()['changesPutBack'], $this->json()['changesKept'], $this->json()['rowsKept']]);
        self::assertSame($held, $this->codes());
        self::assertSame(['F-001'], $this->vendorsOf('P-OLD'));
    }

    /** A pack holds a number of pieces under its code: the number a file changed alone goes back with the rest of the row. */
    public function testAPacksNumberOfPiecesGoesBackWithTheNameAndThePrice(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['pack', '16191234567894', 6, null]]);
        $run = $this->imported('products', "reference,name,unit_price_net,pack_barcode,pack_quantity\nP-OLD,Marteau XL,15,16191234567894,12\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['P-OLD Marteau XL'], []], [$this->json()['changesPutBack'], $this->json()['changesKept']]);
        self::assertSame([['pack', '16191234567894', 6, null]], $this->codes());
        self::assertSame(['Marteau', '12.0000'], $this->productCells('name', 'unit_price_net'));
    }

    /**
     * A value today's rules refuse stays as the file left it and is said, alone: a code another product was given since
     * does not hold back the name and the price.
     */
    public function testAValueRefusedTodayLeavesTheRecordsOthersPutBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '6191234567897', 1, null]]);
        $run = $this->imported('products', "reference,name,unit_price_net,barcode\nP-OLD,Marteau XL,15,8000000000019\n", 'upsert');
        $this->imported('products', "reference,name,unit_code,unit_price_net,barcode\nP-NEW,Clou,H87,1,6191234567897\n");

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['P-OLD Marteau XL'], $this->json()['changesPutBack']);
        self::assertSame([['label' => 'P-OLD Marteau XL', 'column' => 'barcode', 'reason' => 'refused']], $this->fields($this->arrayAt($this->json(), 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame(['Marteau', '12.0000'], $this->productCells('name', 'unit_price_net'));
        self::assertSame([['unit', '8000000000019', 1, null]], $this->codes());
    }

    /** A code the file takes off one product and gives to the next goes back to the first: the last row is undone first. */
    public function testACodeAFileMovedFromOneProductToAnotherGoesBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '6191234567897', 1, null]]);
        $this->imported('products', "reference,name,unit_code,unit_price_net,barcode\nP-TWO,Clou,H87,1,8000000000026\n");
        $run = $this->imported('products', "reference,name,barcode\nP-OLD,Marteau,8000000000019\nP-TWO,Clou,6191234567897\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->json()['changesKept']);
        self::assertSame(['P-OLD' => '6191234567897', 'P-TWO' => '8000000000026'], $this->em()->getConnection()->fetchAllKeyValue('SELECT p.reference, b.code FROM product p JOIN product_barcode b ON b.product_id = p.id ORDER BY p.reference'));
    }

    /** A code the file gave to a product it created is free once that product is gone: the undo tries it again then. */
    public function testACodeAFileMovedToAProductItCreatedGoesBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '6191234567897', 1, null]]);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,barcode\nP-OLD,Marteau XL,,15,8000000000019\nP-NEW,Clou,H87,1,6191234567897\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['P-OLD Marteau XL'], []], [$this->json()['changesPutBack'], $this->json()['changesKept']]);
        self::assertSame(['Marteau', '12.0000'], $this->productCells('name', 'unit_price_net'));
        self::assertSame([['unit', '6191234567897', 1, null]], $this->codes());
    }

    /** One product two rows name, by its reference then by its code: what the second changed goes back before the first. */
    public function testAProductTwoRowsChangedGoesBackToWhatItWasBeforeTheFirst(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '6191234567897', 1, null]]);
        $run = $this->imported('products', "reference,name,barcode\nP-OLD,Marteau XL,\n,Marteau XXL,6191234567897\n", 'upsert');
        self::assertSame(['Marteau XXL'], $this->productCells('name'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->json()['changesKept']);
        self::assertSame(['Marteau'], $this->productCells('name'));
    }

    /** A mark somebody set with no note is a mark all the same: the undo of a file that gave it one leaves it standing. */
    public function testAMarkWithoutANoteIsPutBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->em()->getConnection()->executeStatement('UPDATE product SET to_check = true, check_note = NULL WHERE id = ?', [$this->productId]);
        $run = $this->imported('products', "reference,name,to_check\nP-OLD,Marteau,prix à relire\n", 'upsert');
        self::assertSame([true, 'prix à relire'], $this->productCells('to_check', 'check_note'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([true, null], $this->productCells('to_check', 'check_note'));
    }

    /**
     * A code the product's own pack was given since is refused as a unit's, and stays the pack's; the name put back beside
     * it is written and in the journal as any revision is.
     */
    public function testACodeThePackHoldsSinceLeavesTheNamePutBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '6191234567897', 1, null]]);
        $run = $this->imported('products', "reference,name,barcode\nP-OLD,Marteau XL,8000000000019\n", 'upsert');
        $this->codesOf([['unit', '8000000000019', 1, null], ['pack', '6191234567897', 6, null]]);

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([['label' => 'P-OLD Marteau XL', 'column' => 'barcode', 'reason' => 'refused']], $this->fields($this->arrayAt($this->json(), 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame(['Marteau'], $this->productCells('name'));
        self::assertSame([['unit', '8000000000019', 1, null], ['pack', '6191234567897', 6, null]], $this->codes());
        $revised = $this->em()->getConnection()->fetchFirstColumn("SELECT changes->>'fields' FROM audit_log WHERE action = 'product.revised' AND entity_id = ?", [$this->productId]);
        self::assertCount(2, array_filter(self::strings($revised), static fn (string $fields): bool => str_contains($fields, '"name"')), 'the name the file gave and the one put back are both in the journal');
    }

    /** A group deleted since is named by no customer again: it is said, and the name and the website go back. */
    public function testAGroupGoneSinceLeavesTheRecordsOthersPutBack(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $now = self::heldNow();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        foreach (['Grossistes', 'Détaillants'] as $group) {
            $this->em()->persist(CustomerGroup::create($company, $group, null, $now));
        }
        $this->em()->flush();
        $this->imported('customers', "number,name,website,customer_group\nCLI-0001,Carthage,https://carthage.tn,Grossistes\n");
        $run = $this->imported('customers', "number,name,website,customer_group\nCLI-0001,Carthage Conseil,https://carthage.com,Détaillants\n", 'upsert');
        $this->em()->getConnection()->executeStatement("DELETE FROM customer_group WHERE name = 'Grossistes'");

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['CLI-0001 Carthage Conseil'], $this->json()['changesPutBack']);
        self::assertSame([['label' => 'CLI-0001 Carthage Conseil', 'column' => 'customer_group', 'reason' => 'refused']], $this->fields($this->arrayAt($this->json(), 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame(['Carthage', 'https://carthage.tn'], $this->customerCells('CLI-0001', 'name', 'website'));
    }

    /** The bin's restore of the undo writes the file's codes again, over none but those the undo put back. */
    public function testTheCodesTakenBackAreWrittenAgainWhenTheUndoIs(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->codesOf([['unit', '3017620422003', 1, null], ['unit', '6191234567897', 1, null], ['pack', '16191234567894', 12, null], ['supplier', 'SOT-1', 1, 'F-001']]);
        $held = $this->codes();
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,barcode,pack_barcode,pack_quantity,supplier_number,supplier_code\nP-NEW,Clou,H87,1,,,,,\nP-OLD,Marteau,,,8000000000019,13017620422000,24,F-002,QS-12\n", 'upsert');
        $written = $this->codes();
        $this->undo($run);
        $this->assertImportStands();
        self::assertSame($held, $this->codes());

        $this->queueJob($this->path('record-removals/'.$this->stringAt($this->json(), 'removal').'/restore-job'));

        $this->assertImportStands();
        self::assertSame($written, $this->codes());
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-OLD'));
    }

    /** A vendor a file linked without a code goes with it; one given a code since stays, and why is said. */
    public function testAVendorAProductsFileLinkedIsTakenBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $run = $this->imported('products', "reference,name,supplier_number\nP-OLD,Marteau,F-002\n", 'upsert');
        self::assertSame(['F-002'], $this->vendorsOf('P-OLD'));

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame([], $this->json()['changesKept']);
        self::assertSame([], $this->vendorsOf('P-OLD'));
    }

    /** The stock a file brought is taken back by movements; the home it gave is not read back, and is said. */
    public function testAHomeTheFileGaveIsSaidAsNotPutBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $this->imported('opening-stock', "reference,stock_add\nP-OLD,1\n");
        $code = $this->em()->getConnection()->fetchOne('SELECT l.code FROM stock_location l JOIN stock_movement m ON m.location_id = l.id LIMIT 1');
        self::assertIsString($code);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,home_location,stock_add\nP-OLD,Marteau XL,H87,12,{$code},2\n", 'upsert');

        $this->undo($run);

        $this->assertImportStands();
        self::assertSame(['P-OLD Marteau XL'], $this->arrayAt($this->json(), 'changesPutBack'));
        self::assertSame([['label' => 'P-OLD Marteau XL', 'column' => 'home_location', 'reason' => 'not_put_back']], $this->fields($this->arrayAt($this->json(), 'changesKept'), 'label', 'column', 'reason'));
        self::assertSame('1.000', $this->onHand('P-OLD'));
    }

    public function testWhatAFileChangedIsForgottenOnceNeitherItsUndoNorItsRestoreCanCome(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\n");
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n", 'upsert');
        $until = $this->em()->getConnection()->fetchOne('SELECT undoable_until FROM import_run WHERE id = ?', [$run]);
        self::assertIsString($until);
        // The restore of an undo made at the window's last moment can come one operator window later.
        $window = self::getContainer()->getParameter('app.records.undoable_for');
        $last = (new \DateTimeImmutable($until, new \DateTimeZone('UTC')))->add(new \DateInterval($window));
        $forget = static fn () => self::getContainer()->get(ForgetImportChangesEveryHour::class)();

        $left = $last->getTimestamp() - self::heldNow()->getTimestamp();
        $this->moveClock('+'.($left - 1).' seconds');
        $forget();
        self::assertSame(1, $this->changesKept($run));

        $this->moveClock('+'.($left + 1).' seconds');
        $forget();
        self::assertSame(0, $this->changesKept($run));
    }

    private function changesKept(string $run): int
    {
        $count = $this->em()->getConnection()->fetchOne('SELECT count(*) FROM import_run_change WHERE run_id = ?', [$run]);
        self::assertIsInt($count);

        return $count;
    }

    /** @return list<mixed> the customer's columns, in the order named */
    private function customerCells(string $number, string ...$columns): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT '.implode(', ', $columns).' FROM customer WHERE number = ?', [$number]);
        self::assertIsArray($row);

        return array_values($row);
    }

    /** @return list<mixed> the product's columns, in the order named */
    private function productCells(string ...$columns): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT '.implode(', ', $columns).' FROM product WHERE id = ?', [$this->productId]);
        self::assertIsArray($row);

        return array_values($row);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions, bool $prove = true): void
    {
        $this->createUser('shop@twes.local', self::PASSWORD, $this->company, ['company.read', ...$permissions], 'member');
        $this->login('shop@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        if ($prove) {
            $this->stepUp(self::PASSWORD);
        }
    }

    /**
     * Imports the file, committed, and answers the import's id.
     *
     * @param array<string, string> $choices
     * @param list<string>          $switches
     */
    private function imported(string $subject, string $contents, string $mode = 'create', array $choices = [], array $switches = []): string
    {
        $this->import($subject, $contents, $mode, choices: $choices, switches: $switches);
        $this->assertImportStands();
        $report = $this->json();
        self::assertSame([true, []], [$report['committed'], $report['rejected']], json_encode($report['rejected']) ?: '');

        return $this->stringAt($report, 'run');
    }

    /**
     * @param array<string, string> $choices
     * @param list<string>          $switches
     */
    private function import(string $subject, string $contents, string $mode, bool $dryRun = false, array $choices = [], array $switches = []): void
    {
        $this->importFile($this->path('import-jobs/'.$subject), $subject.'.csv', $contents, ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0', 'choices' => $choices, 'switches' => $switches]);
    }

    /** @return array{string, string} a file that counted P-OLD from 5 to 2 and P-SEC from 4 to 1, and the product P-OLD was merged into since */
    private function countedThenMerged(): array
    {
        $this->signedIn(['product.read', 'product.write', 'product.remove', 'product.cost.read', 'stock.read', 'stock.write']);
        foreach (['P-SEC', 'P-KEPT'] as $reference) {
            $this->postJson($this->path('products'), $this->product($reference));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $kept = $this->stringAt($this->json(), 'id');
        $this->imported('opening-stock', "reference,stock_count\nP-OLD,5\nP-SEC,4\n", 'upsert');
        // A count in the same second is taken as after, so the second file is a minute later.
        $this->moveClock('+1 minute');
        $run = $this->imported('opening-stock', "reference,stock_count\nP-OLD,2\nP-SEC,1\n", 'upsert');
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$this->productId]]);
        self::assertResponseIsSuccessful();

        return [$run, 'P-KEPT'];
    }

    /** @return array<string, mixed> */
    private function product(string $reference): array
    {
        $unit = $this->em()->getConnection()->fetchOne('SELECT unit_id FROM product WHERE reference = ?', ['P-OLD']);
        self::assertIsString($unit);

        return ['reference' => $reference, 'name' => $reference, 'kind' => 'goods', 'unitId' => $unit, 'unitPriceNet' => '12'];
    }

    private function undo(string $run): void
    {
        $this->queueJob($this->path('import-runs/'.$run.'/undo-job'));
    }

    /**
     * The named fields of each row of a list, in that order.
     *
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function fields(array $rows, string ...$names): array
    {
        $out = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $out[] = array_combine($names, \array_map(static fn (string $name): mixed => $row[$name] ?? null, $names));
        }

        return $out;
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            self::assertIsString($value);
            $out[] = $value;
        }

        return $out;
    }

    private function customerId(string $number): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM customer WHERE number = ?', [$number]);
        self::assertIsString($id);

        return $id;
    }

    /** @return list<string> */
    private function customerNumbers(): array
    {
        return self::strings($this->em()->getConnection()->fetchFirstColumn('SELECT number FROM customer ORDER BY number'));
    }

    /** @return list<string> */
    private function productReferences(): array
    {
        return self::strings($this->em()->getConnection()->fetchFirstColumn('SELECT reference FROM product ORDER BY reference'));
    }

    /** @return list<string> */
    private function vendorsOf(string $reference): array
    {
        return self::strings($this->em()->getConnection()->fetchFirstColumn('SELECT v.number FROM product_vendor pv JOIN vendor v ON v.id = pv.vendor_id JOIN product p ON p.id = pv.product_id WHERE p.reference = ? ORDER BY v.number', [$reference]));
    }

    /** @param list<array{string, string, int, ?string}> $codes role, code, quantity and the vendor's number */
    private function codesOf(array $codes): void
    {
        $this->em()->clear();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $vendorOf = function (?string $number): ?Uuid {
            $id = null === $number ? null : $this->em()->getConnection()->fetchOne('SELECT id::text FROM vendor WHERE number = ?', [$number]);

            return \is_string($id) ? Uuid::fromString($id) : null;
        };
        static::getContainer()->get(ManageProducts::class)->replaceBarcodes($company, Uuid::fromString($this->productId), \array_map(static fn (array $code): BarcodeInput => new BarcodeInput($code[0], $code[1], $code[2], $vendorOf($code[3])), $codes), null);
    }

    /** @return list<array{string, string, int, ?string}> the product's codes: role, code, quantity and the vendor's number */
    private function codes(): array
    {
        $this->em()->clear();
        $product = $this->em()->find(Product::class, Uuid::fromString($this->productId));
        self::assertNotNull($product);

        return \array_map(static fn (ProductBarcode $row): array => [$row->getRole()->value, $row->getCode(), $row->getQuantity(), $row->getSupplier()?->getNumber()], $product->getBarcodes());
    }

    private function onHand(string $reference): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(m.quantity), 0)::numeric(14,3)::text FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', [$reference]);
        self::assertIsString($sum);

        return $sum;
    }

    /** @return list<mixed> what the stock movements report says of P-OLD, then « Dernier coût saisi » */
    private function receivedCountedClosingAndLastCost(): array
    {
        [$from, $to] = [self::dayOf($this->company, '-1 day'), self::dayOf($this->company, '+1 day')];
        $this->getJson($this->path("reports/stock-movements?from=$from&to=$to"));
        self::assertResponseIsSuccessful();
        $cells = null;
        foreach ($this->arrayAt($this->json(), 'rows') as $row) {
            self::assertIsArray($row);
            self::assertIsArray($row['cells'] ?? null);
            if ('P-OLD' === ($row['cells']['reference'] ?? null)) {
                $cells = $row['cells'];
            }
        }
        self::assertIsArray($cells, 'the report has a row for P-OLD');
        $this->getJson($this->path('stock-options/receipt-cost').'?productId='.$this->productId);
        self::assertResponseIsSuccessful();

        return [$cells['received'], $cells['counted'], $cells['closing'], $this->json()['lastCost'] ?? null];
    }

    /** What the product's stock is worth, as the valuation sums it. */
    private function value(string $reference): string
    {
        $value = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(CASE WHEN m.unit_cost IS NULL THEN 0 ELSE m.quantity * m.unit_cost + COALESCE(m.revaluation, 0) END), 0)::numeric(20,7)::text FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', [$reference]);
        self::assertIsString($value);

        return $value;
    }

    private function taxId(string $code): Uuid
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax->getId();
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
