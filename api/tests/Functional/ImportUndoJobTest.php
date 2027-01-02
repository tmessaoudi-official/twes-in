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
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Products\Application\PriceOnCostMove;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\RealtimePublisher;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\RecordingRealtimePublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Annuler cet import » and the bin's restore of what it took run on the worker, as the import itself does: the
 * request refuses at once what cannot be taken back or put back, queues the rest, and the job keeps what the request
 * answered before, and what the work said beyond its subject, for the screen waiting on it.
 */
final class ImportUndoJobTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->set(RealtimePublisher::class, new RecordingRealtimePublisher());
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('H87', $this->company->getId());
        self::assertNotNull($unit);
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($tax);
        $product = Product::create($this->company, 'P-OLD', new ProductDetails('Marteau', null, ProductKind::Goods, '12.000'), $unit, null, [$tax->getId()], self::heldNow());
        $this->em()->persist($product);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testAnUndoRunsOnTheWorkerAndItsJobKeepsWhatTheUndoAnswers(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\nCLI-0002,Atlas Bois\n");

        $job = $this->undoJob($run);
        self::assertSame(['CLI-0001', 'CLI-0002'], $this->customerNumbers(), 'nothing is taken back before the worker runs it');
        self::assertSame($job, $this->undoJob($run), 'a second press while it waits answers the job already queued');
        $this->jobHandedOut($job);

        $ended = $this->job($job);
        self::assertSame(['undo', 'done', null], [$ended['kind'], $ended['status'], $ended['reason']]);
        $report = $this->section($ended, 'report');
        self::assertSame(['CLI-0001 Carthage Conseil', 'CLI-0002 Atlas Bois'], array_column($this->arrayAt($report, 'removed'), 'label'));
        self::assertIsString($report['removal']);
        self::assertSame([], $this->customerNumbers());
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'import.undone' AND entity_id = ?", [$run]));

        // Taken back once: the next press is refused at once, and queues nothing.
        $this->postJson($this->path('import-runs/'.$run.'/undo-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('import_undone', $this->json()['error'] ?? null);
        self::assertSame(0, $this->deliverQueued());
    }

    public function testAnUndoIsRefusedAtOnceWithoutTheProofOrTheRightOrForAnotherCompany(): void
    {
        $this->signedIn(['customer.read', 'customer.write'], prove: false);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");

        $this->postJson($this->path('import-runs/'.$run.'/undo-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null);

        $this->postJson($this->path('import-runs/'.Uuid::v7()->toRfc4122().'/undo-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('reader@twes.local', self::PASSWORD, $company, ['company.read', 'customer.read'], 'reader');
        $this->login('reader@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        // Whoever may not write the subject meets the 404 a stranger does, as the undo at once answers.
        $this->postJson($this->path('import-runs/'.$run.'/undo-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertSame(0, $this->deliverQueued());
        self::assertSame(['CLI-0001'], $this->customerNumbers());
    }

    public function testStockOthersStandOnSinceEndsTheJobRefusedWhereTheCompanySaysSoAndTakesNothingBack(): void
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

        $job = $this->undoJob($run);
        $this->deliverQueued();

        $ended = $this->job($job);
        self::assertSame(['refused', 'import_stock_stands'], [$ended['status'], $ended['reason']]);
        $report = $this->section($ended, 'report');
        self::assertSame([['reference' => 'P-OLD', 'reason' => 'below_zero']], \array_map(static fn (mixed $row): array => \is_array($row) ? array_intersect_key($row, ['reference' => 0, 'reason' => 0]) : [], $this->arrayAt($report, 'stands')));
        self::assertSame('1.000', $this->onHand('P-OLD'));
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM import_run WHERE undone_at IS NOT NULL'), 'the import stays undoable');
    }

    public function testAnUndoWhosePersonLeftOrWhoseModuleWasSwitchedOffMeanwhileIsRefusedAndTakesNothingBack(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $run = $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");
        $left = $this->undoJob($run);
        $this->em()->getConnection()->executeStatement("DELETE FROM membership WHERE user_id = (SELECT id FROM \"user\" WHERE email = 'shop@twes.local')");
        $this->deliverQueued();
        $this->login('shop@twes.local', self::PASSWORD);
        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, reason FROM import_job WHERE id = ?', [$left]);
        self::assertSame(['status' => 'refused', 'reason' => 'not_a_member'], $row);
        self::assertSame(['CLI-0001'], $this->customerNumbers());

        $this->em()->getConnection()->executeStatement('DELETE FROM import_job');
        $this->signedIn(['customer.read', 'customer.write'], email: 'second@twes.local');
        $switchedOff = $this->undoJob($run);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(ModuleState::of($company, 'customers', false, self::heldNow()));
        $this->em()->flush();
        $this->deliverQueued();
        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, reason FROM import_job WHERE id = ?', [$switchedOff]);
        self::assertSame(['status' => 'refused', 'reason' => 'not_found'], $row, 'met as a stranger meets a subject the company switched off');
        self::assertSame(['CLI-0001'], $this->customerNumbers());
    }

    public function testTheBinPutsAnUndoneImportBackOnTheWorkerAndTheJobSaysTheCellsItKept(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage\n");
        $run = $this->imported('customers', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.tn\nCLI-0002,Atlas Bois,\n", 'upsert');
        $undo = $this->undoJob($run);
        $this->deliverQueued();
        $report = $this->job($undo)['report'];
        self::assertIsArray($report);
        $removal = $report['removal'];
        self::assertIsString($removal);
        $this->em()->getConnection()->executeStatement("UPDATE customer SET name = 'Carthage Export' WHERE number = 'CLI-0001'");

        $job = $this->restoreJob($removal);
        self::assertSame(['CLI-0001'], $this->customerNumbers(), 'nothing is put back before the worker runs it');
        self::assertSame($job, $this->restoreJob($removal), 'a second press while it waits answers the job already queued');
        $this->jobHandedOut($job);

        $ended = $this->job($job);
        self::assertSame(['restore', 'done', null], [$ended['kind'], $ended['status'], $ended['reason']]);
        $restored = $ended['report'];
        self::assertIsArray($restored);
        self::assertSame([$removal, 'import', 'restored'], [$restored['id'], $restored['kind'], $restored['state']]);
        self::assertSame(['CLI-0001', 'CLI-0002'], $this->customerNumbers());
        self::assertSame(['Carthage Export', 'https://carthage.tn'], $this->customerCells('CLI-0001', 'name', 'website'));
        self::assertSame([['kind' => RestoreUndoneImport::CHANGES_KEPT, 'id' => $run, 'params' => ['count' => 1]]], $ended['effects'], 'what the restore said beyond its records reaches the screen through the job');
        $this->getJson($this->path('import-runs'));
        self::assertNull($this->jsonList()[0]['undoneAt']);

        $this->postJson($this->path('record-removals/'.$removal.'/restore-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('removal_restored', $this->json()['error'] ?? null);
    }

    public function testAStockCountSinceTheUndoEndsTheRestoreJobRefusedAndPutsNothingBack(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        $undo = $this->undoJob($run);
        $this->deliverQueued();
        $report = $this->job($undo)['report'];
        self::assertIsArray($report);
        $removal = $report['removal'];
        self::assertIsString($removal);
        $place = $this->em()->getConnection()->fetchOne('SELECT m.location_id FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ? LIMIT 1', ['P-OLD']);
        self::assertIsString($place);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(KeepStock::class)->count($company, Uuid::fromString($this->productId), Uuid::fromString($place), '2', null);

        $job = $this->restoreJob($removal);
        $this->deliverQueued();

        $ended = $this->job($job);
        self::assertSame(['refused', 'restore_stock_stands', ['stands' => [['reference' => 'P-OLD', 'location' => '000', 'reason' => 'counted_since']]]], [$ended['status'], $ended['reason'], $ended['report']]);
        self::assertSame(['P-OLD'], $this->productReferences());
        self::assertSame('2.000', $this->onHand('P-OLD'));
    }

    /**
     * Stock an import wrote and its undo took back leaves nothing in the old unit, so the product is free of it; the bin
     * then no longer puts those pieces back on a product now counted otherwise.
     *
     * @param array<string, string> $changed
     */
    #[DataProvider('whatAnUndoneStockFrees')]
    public function testAnUndoneImportFreesTheProductAndIsNotPutBackOnOneChangedSince(array $changed): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-NEW,Vis neuve,H87,1,0.2,5\nP-OLD,Marteau,H87,12,4,3\n", 'upsert');
        if (isset($changed['unitId'])) {
            $metre = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($changed['unitId'], $this->company->getId());
            self::assertNotNull($metre);
            $changed['unitId'] = $metre->getId()->toRfc4122();
        }
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('H87', $this->company->getId());
        self::assertNotNull($unit);
        $product = ['reference' => 'P-OLD', 'name' => 'Marteau', 'description' => null, 'kind' => 'goods', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '12', 'costPrice' => '4', 'categoryId' => null, 'defaultTaxComponentIds' => [], 'customFields' => [], 'isActive' => true];
        $save = function () use ($product, $changed): void {
            $this->sendJson('PUT', $this->path('products/'.$this->productId), [...$product, ...$changed, 'version' => $this->storedVersion('product', $this->productId)]);
        };
        $save();
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'stock that stands holds the product');
        $undo = $this->undoJob($run);
        $this->deliverQueued();
        $report = $this->job($undo)['report'];
        self::assertIsArray($report);
        $removal = $report['removal'];
        self::assertIsString($removal);

        $save();
        self::assertResponseIsSuccessful();
        $job = $this->restoreJob($removal);
        $this->deliverQueued();

        $ended = $this->job($job);
        self::assertSame(['refused', 'restore_stock_stands', ['stands' => [['reference' => 'P-OLD', 'location' => '000', 'reason' => 'product_changed']]]], [$ended['status'], $ended['reason'], $ended['report']]);
        self::assertSame(['P-OLD'], $this->productReferences(), 'nothing of it came back');
        self::assertSame('0.000', $this->onHand('P-OLD'));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function whatAnUndoneStockFrees(): iterable
    {
        yield 'its unit' => [['unitId' => 'MTR']];
        yield 'how it is told apart' => [['tracking' => 'lot']];
        yield 'what it is' => [['kind' => 'service']];
    }

    public function testOnlyAnImportsUndoIsPutBackAsAJob(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'customer.remove']);
        $this->imported('customers', "number,name\nCLI-0001,Carthage Conseil\n");
        $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => [$this->em()->getConnection()->fetchOne("SELECT id FROM customer WHERE number = 'CLI-0001'")]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path('record-removals/'.$removal.'/restore-job'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->deliverQueued());
    }

    /** A cost a file moves on a product whose price it does not name moves its margin, said by the job as the import's own answer once said it. */
    public function testWhatAnImportSaysBeyondItsRowsIsKeptOnItsJob(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->send('products', "reference,name,unit_code,unit_price_net,cost_price\nP-1,Vis 6x40,H87,1.000,0.400\n", 'create');
        $this->deliverQueued();

        $job = $this->send('products', "reference,name,unit_code,cost_price\nP-1,Vis 6x40,H87,0.500\n", 'upsert');
        $this->deliverQueued();

        $ended = $this->job($job);
        self::assertSame('done', $ended['status']);
        $product = $this->em()->getConnection()->fetchOne("SELECT id FROM product WHERE reference = 'P-1'");
        self::assertSame([['kind' => PriceOnCostMove::MARGIN_MOVED, 'id' => $product, 'params' => []]], $ended['effects']);
    }

    /** A file's cost typed ten times too high, some of its goods gone before it is undone: what is left is worth its cost. */
    public function testAnImportUndoneAfterGoodsLeftLeavesTheOthersWorthWhatTheyCostAndPutBackAsTheyWere(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write']);
        $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-9,Vis neuve,H87,20,10,10\n");
        $run = $this->imported('products', "reference,name,unit_code,unit_price_net,cost_price,stock_add\nVIS-9,Vis neuve,H87,20,100,10\nVIS-10,Vis longue,H87,20,10,1\n", 'upsert');
        $this->em()->clear();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $row = $this->em()->getConnection()->fetchAssociative("SELECT m.location_id, m.product_id FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = 'VIS-9' LIMIT 1");
        self::assertIsArray($row);
        self::assertSame(['20.000', '1100.000'], $this->valued('VIS-9'));
        static::getContainer()->get(KeepStock::class)->writeOff($company, Uuid::fromString(self::text($row['product_id'])), Uuid::fromString(self::text($row['location_id'])), '5', StockLossReason::Broken, null, null);
        self::assertSame(['15.000', '825.000'], $this->valued('VIS-9'));

        $undo = $this->undoJob($run);
        $this->deliverQueued();
        $report = $this->job($undo)['report'];
        self::assertIsArray($report);
        self::assertIsString($report['removal']);
        self::assertSame(['5.000', '50.000'], $this->valued('VIS-9'));

        $this->restoreJob($report['removal']);
        $this->deliverQueued();
        self::assertSame(['15.000', '825.000'], $this->valued('VIS-9'));
    }

    /** @return list<mixed> the product's quantity and what it is worth */
    private function valued(string $reference): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT sum(m.quantity)::numeric(14,3)::text AS quantity, sum(m.quantity * m.unit_cost + coalesce(m.revaluation, 0))::numeric(14,3)::text AS worth FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', [$reference]);
        self::assertIsArray($row);

        return array_values($row);
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions, bool $prove = true, string $email = 'shop@twes.local'): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        // A role of each person's own: the company names each role once.
        $this->createUser($email, self::PASSWORD, $company, ['company.read', ...$permissions], 'member '.$email);
        $this->login($email, self::PASSWORD);
        self::assertResponseIsSuccessful();
        if ($prove) {
            $this->stepUp(self::PASSWORD);
        }
    }

    /** Imports the file at once, committed, and answers the import's id. */
    private function imported(string $subject, string $contents, string $mode = 'create'): string
    {
        $this->importFile($this->path('import-jobs/'.$subject), $subject.'.csv', $contents, ['mode' => $mode, 'dryRun' => '0']);
        $this->assertImportStands();
        $this->getJson($this->path('import-runs'));

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    /** The job's id, once the request took the file. */
    private function send(string $subject, string $contents, string $mode): string
    {
        $this->uploadFile($this->path('import-jobs/'.$subject), $subject.'.csv', $contents, 'file', ['mode' => $mode, 'dryRun' => '0']);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * The worker handed the job's message: the client's next request boots another kernel, whose in-memory queue lost
     * what the request before the second press queued, which the job in the database still waits for.
     */
    private function jobHandedOut(string $job): void
    {
        $tokens = static::getContainer()->get(TokenStorageInterface::class);
        $signedIn = $tokens->getToken();
        $tokens->setToken(null);
        try {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new ImportToRun(Uuid::fromString($job)), [new ReceivedStamp('imports')]));
        } finally {
            $tokens->setToken($signedIn);
        }
    }

    private function undoJob(string $run): string
    {
        $this->postJson($this->path('import-runs/'.$run.'/undo-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);

        return $this->stringAt($this->json(), 'id');
    }

    private function restoreJob(string $removal): string
    {
        $this->postJson($this->path('record-removals/'.$removal.'/restore-job'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array<string, mixed> */
    private function job(string $id): array
    {
        $this->getJson($this->path('import-jobs/'.$id));
        self::assertResponseIsSuccessful();

        return $this->json();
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

    /** @return list<mixed> */
    private function customerCells(string $number, string ...$columns): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT '.implode(', ', $columns).' FROM customer WHERE number = ?', [$number]);
        self::assertIsArray($row);

        return array_values($row);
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

    private function onHand(string $reference): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(m.quantity), 0)::numeric(14,3)::text FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE p.reference = ?', [$reference]);
        self::assertIsString($sum);

        return $sum;
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
