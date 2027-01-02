<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Infrastructure\Export\StockMovementExport;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesMovedDocuments;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Annuler ce mouvement » (docs/SPEC.md § 7, 2026-10-15 20:00): what a person recorded by mistake is taken back by a
 * linked counter-movement, never by changing or deleting the movement, and the stock and what it is worth read as before.
 */
final class StockReversalTest extends ApiTestCase
{
    use MakesMovedDocuments;

    private Company $company;
    private string $laptopId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '900', '400'), $piece, null, [], $now);
        $this->em()->persist($laptop);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        $this->laptopId = $laptop->getId()->toRfc4122();
        $this->createUser('keeper@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write', 'product.cost.read', 'product.read', 'company.read'], 'keeper');
        $this->createUser('blind@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'blind');
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['stock.read'], 'reader');
        $this->login('keeper@twes.local', 'password-1234');
    }

    public function testAReceiptTakenBackLeavesTheStockAndItsWorthAsBefore(): void
    {
        $site = $this->site();
        $this->receive($site, '10', '500');
        $wrong = $this->receive($site, '4', '800');

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $reversal = $this->json();
        self::assertSame(['reversal', 'out', '-4.000', $wrong], [$reversal['sourceType'], $reversal['kind'], $reversal['quantity'], $reversal['reversesMovementId']]);
        self::assertNotNull($reversal['recordedBy'], 'the reversal keeps who took the movement back');

        $line = $this->valuationLine();
        self::assertSame(['10.000', '500.0000', '5000.000'], [$line['quantity'], $line['unitCost'], $line['value']], 'the average is what it was before the receipt');

        // The movement stays, and says it was taken back by which one.
        $this->getJson($this->path("stock-movements?productId[]={$this->laptopId}"));
        self::assertResponseIsSuccessful();
        $rows = $this->rowsById();
        self::assertSame($reversal['id'], $rows[$wrong]['reversedById']);
        self::assertFalse($rows[$wrong]['reversible']);
        self::assertFalse($rows[$this->stringAt($reversal, 'id')]['reversible'], 'a reversal is not taken back: the movement is recorded again');
        self::assertSame([], $this->effects(), 'a receipt that moved no cost says nothing more');
    }

    /**
     * 10 at 10, 10 more typed at 100 by mistake, 5 gone at the average of 55: taken back at its own cost alone, the
     * receipt would leave 5 pieces worth less than nothing, and refuse the right one.
     */
    public function testAReceiptTakenBackAfterGoodsLeftLeavesTheOthersWorthWhatTheyCost(): void
    {
        $site = $this->site();
        $this->receive($site, '10', '10');
        $wrong = $this->receive($site, '10', '100');
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '5', 'reason' => 'broken']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([['kind' => 'stock.reversed_cost_of_sales', 'id' => $this->laptopId, 'params' => ['costOfSales' => '-225.0000']]], $this->effects());
        $line = $this->valuationLine();
        self::assertSame(['5.000', '10.0000', '50.000'], [$line['quantity'], $line['unitCost'], $line['value']]);

        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '10', 'unitCost' => '10', 'applyCost' => 'average']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $line = $this->valuationLine();
        self::assertSame(['15.000', '10.0000', '150.000'], [$line['quantity'], $line['unitCost'], $line['value']]);
    }

    /** Received on the wrong article, or before its unit was right: taken back, it no longer holds the article. */
    public function testAProductWhoseOnlyReceiptWasTakenBackChangesItsUnitAndItsTracking(): void
    {
        $hour = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('HUR', $this->company->getId());
        self::assertNotNull($hour);
        $this->createUser('seller@twes.local', 'password-1234', $this->company, ['product.read', 'product.write', 'stock.read', 'stock.write', 'product.cost.read'], 'seller');
        $this->login('seller@twes.local', 'password-1234');
        $laptop = ['reference' => 'ART-001', 'name' => 'Portable', 'description' => null, 'kind' => 'goods', 'unitId' => $hour->getId()->toRfc4122(), 'unitPriceNet' => '900', 'costPrice' => '400', 'categoryId' => null, 'defaultTaxComponentIds' => [], 'customFields' => [], 'isActive' => true, 'tracking' => 'lot'];
        $save = function () use ($laptop): void {
            $this->sendJson('PUT', $this->path("products/{$this->laptopId}"), [...$laptop, 'version' => $this->storedVersion('product', $this->laptopId)]);
        };
        $wrong = $this->receive($this->site(), '4', '400');

        $save();
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a receipt that stands holds the unit');

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $save();
        self::assertResponseIsSuccessful();
        self::assertSame(['lot', $hour->getId()->toRfc4122()], [$this->json()['tracking'], $this->json()['unitId']]);
    }

    public function testTheStockReportCountsAReversalInTheColumnOfWhatItTookBack(): void
    {
        $site = $this->site();
        $this->receive($site, '10', '500');
        $wrong = $this->receive($site, '4', '800');
        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        [$from, $to] = [self::dayOf($this->company, '-1 day'), self::dayOf($this->company, '+1 day')];
        $this->getJson($this->path("reports/stock-movements?from=$from&to=$to"));
        self::assertResponseIsSuccessful();
        $first = $this->arrayAt($this->json(), 'rows')[0] ?? null;
        self::assertIsArray($first);
        $cells = $first['cells'] ?? null;
        self::assertIsArray($cells);
        self::assertSame(['10.000', '0.000', '10.000'], [$cells['received'], $cells['lost'], $cells['closing']]);
    }

    /** The cost of a receipt taken back is not offered as the one last paid. */
    public function testTheLastCostTypedIsTheOneOfAReceiptStillStanding(): void
    {
        $site = $this->site();
        $this->receive($site, '10', '500');
        $this->moveClock('+1 minute');
        $wrong = $this->receive($site, '4', '800');
        $this->getJson($this->path('stock-options/receipt-cost').'?productId='.$this->laptopId);
        self::assertSame('800.0000', $this->json()['lastCost'] ?? null);

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->path('stock-options/receipt-cost').'?productId='.$this->laptopId);
        self::assertSame('500.0000', $this->json()['lastCost'] ?? null);
    }

    public function testAMoveTakenBackPutsTheGoodsBackWhereTheyWere(): void
    {
        $site = $this->site();
        $shelf = $this->aLocation('RAYON-1');
        $this->receive($site, '10', '500');
        $this->postJson($this->path('stock-movements'), ['operation' => 'move', 'productId' => $this->laptopId, 'locationId' => $site, 'toLocationId' => $shelf, 'quantity' => '3']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $left = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("stock-movements/$left/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertSame(['10.000', '0.000'], [$this->onHand($site), $this->onHand($shelf)]);
        self::assertSame(2, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM stock_movement WHERE source_type = 'reversal'"), 'both halves of the move are taken back');
        self::assertSame('5000.000', $this->valuationLine()['value']);

        // Either half names the same move: it is taken back once.
        $arrived = $this->em()->getConnection()->fetchOne("SELECT id FROM stock_movement WHERE source_type = 'move' AND quantity > 0");
        self::assertIsString($arrived);
        $this->postJson($this->path("stock-movements/$arrived/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['reversed', []], $this->refusedWholeAs());
    }

    public function testAMoveWhoseGoodsLeftTheirNewPlaceStaysAsItIs(): void
    {
        $site = $this->site();
        $shelf = $this->aLocation('RAYON-1');
        $this->receive($site, '10', '500');
        $this->postJson($this->path('stock-movements'), ['operation' => 'move', 'productId' => $this->laptopId, 'locationId' => $site, 'toLocationId' => $shelf, 'quantity' => '3']);
        $left = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->laptopId, 'locationId' => $shelf, 'quantity' => '2', 'reason' => 'broken']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path("stock-movements/$left/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['below_zero', []], $this->refusedWholeAs());
        self::assertSame(['7.000', '1.000'], [$this->onHand($site), $this->onHand($shelf)]);
    }

    public function testALossTakenBackBringsTheGoodsBackAtWhatTheyLeftAt(): void
    {
        $site = $this->site();
        $this->receive($site, '10', '500');
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '2', 'reason' => 'broken']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $loss = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("stock-movements/$loss/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['in', '2.000', null], [$this->json()['kind'], $this->json()['quantity'], $this->json()['reason']]);

        $line = $this->valuationLine();
        self::assertSame(['10.000', '5000.000'], [$line['quantity'], $line['value']]);
        [$from, $to] = [self::dayOf($this->company, '-1 day'), self::dayOf($this->company, '+1 day')];
        $this->getJson($this->path("reports/stock-movements?from=$from&to=$to"));
        $first = $this->arrayAt($this->json(), 'rows')[0] ?? null;
        self::assertIsArray($first);
        $cells = $first['cells'] ?? null;
        self::assertIsArray($cells);
        self::assertSame('0.000', $cells['lost'], 'a loss taken back was not lost');
    }

    public function testAReceiptACountStandsOnIsCountedAgainNotTakenBack(): void
    {
        $site = $this->site();
        $wrong = $this->receive($site, '10', '500');
        $this->postJson($this->path('stock-movements'), ['operation' => 'count', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '8']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $count = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['counted_since', []], $this->refusedWholeAs());

        // A count is put right by counting again: taking it back would bring back the figure it corrected.
        $this->postJson($this->path("stock-movements/$count/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['count_again', []], $this->refusedWholeAs());
        self::assertSame('8.000', $this->onHand($site));
    }

    public function testAReceiptWhoseGoodsAreGoneStaysAsItIs(): void
    {
        $site = $this->site();
        $wrong = $this->receive($site, '10', '500');
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '5', 'reason' => 'stolen']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['below_zero', []], $this->refusedWholeAs());
    }

    public function testWhatADocumentOrAFileMovedIsPutRightThere(): void
    {
        $site = $this->site();
        $product = $this->em()->find(Product::class, Uuid::fromString($this->laptopId));
        $location = $this->em()->find(StockLocation::class, Uuid::fromString($site));
        self::assertNotNull($product);
        self::assertNotNull($location);
        $repository = static::getContainer()->get(StockMovementRepository::class);
        $sale = StockMovement::sale($product, $location, '1', $this->anInvoiceAt($location), self::heldNow());
        $ordered = StockMovement::receipt($product, $location, '2', null, self::heldNow(), sourceId: Uuid::v7());
        $imported = StockMovement::receipt($product, $location, '3', null, self::heldNow());
        $imported->importedBy(Uuid::v7());
        self::inATransaction(static fn () => $repository->save($sale, $ordered, $imported));

        foreach ([[$sale, 'not_reversible'], [$ordered, 'receipt_undo'], [$imported, 'import_undo']] as [$movement, $reason]) {
            $id = $movement->getId()->toRfc4122();
            $this->postJson($this->path("stock-movements/$id/reversal"), []);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, $reason);
            self::assertSame([$reason, []], $this->refusedWholeAs());
        }
    }

    public function testAReceiptThatMovedTheProductsCostNamesItAndLeavesItToBeCorrected(): void
    {
        $site = $this->site();
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '4', 'unitCost' => '800', 'applyCost' => 'last']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $wrong = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([['kind' => 'stock.reversed_cost_kept', 'id' => $this->laptopId, 'params' => ['cost' => '800.0000']]], $this->effects());
        $cost = $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE id = ?', [$this->laptopId]);
        self::assertSame('800.0000', $cost, 'the catalogue cost is the company\'s to put right');
    }

    public function testSomeoneWhoCannotReadCostsIsToldWithoutTheFigure(): void
    {
        $site = $this->site();
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $site, 'quantity' => '4', 'unitCost' => '800', 'applyCost' => 'last']);
        $wrong = $this->stringAt($this->json(), 'id');
        $this->login('blind@twes.local', 'password-1234');

        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([['kind' => 'stock.reversed_cost_kept', 'id' => $this->laptopId, 'params' => ['cost' => null]]], $this->effects());
    }

    /**
     * A receipt « à compléter » taken back was taken back at the worth it was given: nobody is asked for its cost any
     * more, and a cost entered after would move the receipt alone.
     */
    public function testAReceiptLeftForItsCostAndTakenBackAsksNoCost(): void
    {
        $this->login('blind@twes.local', 'password-1234');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $this->site(), 'quantity' => '4']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertTrue($this->json()['costToComplete']);
        $wrong = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->login('keeper@twes.local', 'password-1234');
        $this->getJson($this->path('stock-movements?costToComplete=yes'));
        self::assertSame(0, $this->jsonPage()['totalItems']);
        // Nor does its own row ask for it in the whole list, nor in the file made of that list.
        $this->getJson($this->path('stock-movements'));
        $row = $this->rowsById()[$wrong] ?? [];
        self::assertNotNull($row['reversedById'] ?? null);
        self::assertFalse($row['costToComplete'] ?? null);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $file = iterator_to_array(static::getContainer()->get(StockMovementExport::class)->rows($company, new ExportQuery([])), false);
        self::assertCount(2, $file);
        self::assertSame(['no', 'no'], array_column($file, 13), 'cost_to_complete');
        // Nor does « À surveiller » send a cost reader to it.
        $this->getJson($this->path('watch/stock.receipt_cost_to_complete'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList());
        $this->postJson($this->path("stock-movements/$wrong/cost"), ['unitCost' => '500']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('0.000', $this->onHand($this->site()));
    }

    /** « À surveiller » dates a receipt by the company's day: half past eleven in the evening UTC is the next day in Tunis. */
    public function testAReceiptWaitingForItsCostIsDatedByTheCompanysDay(): void
    {
        $this->login('blind@twes.local', 'password-1234');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $this->site(), 'quantity' => '4']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->em()->getConnection()->executeStatement("UPDATE stock_movement SET at = '2026-01-15 23:30:00', received_on = NULL");

        $this->login('keeper@twes.local', 'password-1234');
        $this->getJson($this->path('watch/stock.receipt_cost_to_complete'));
        self::assertResponseIsSuccessful();
        self::assertSame(['2026-01-16'], \array_map(fn (array $row): mixed => $this->section($row, 'params')['receivedOn'] ?? null, $this->jsonList()));
    }

    public function testOnlySomeoneWhoKeepsTheStockTakesAMovementBack(): void
    {
        $wrong = $this->receive($this->site(), '4', '800');
        $this->login('reader@twes.local', 'password-1234');

        // A role that does not keep the stock is answered as a stranger is, as every write of the company is.
        $this->postJson($this->path("stock-movements/$wrong/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_movement'));

        $this->login('keeper@twes.local', 'password-1234');
        $nobody = Uuid::v7()->toRfc4122();
        $this->postJson($this->path("stock-movements/$nobody/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function receive(string $locationId, string $quantity, string $unitCost): string
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $locationId, 'quantity' => $quantity, 'unitCost' => $unitCost]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function aLocation(string $code): string
    {
        $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->establishmentId(), 'parentId' => $this->site(), 'kind' => 'zone', 'code' => $code, 'name' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array<string, array<string, mixed>> the page's movements by id */
    private function rowsById(): array
    {
        $rows = [];
        foreach ($this->jsonList() as $row) {
            $rows[$this->stringAt($row, 'id')] = $row;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function valuationLine(): array
    {
        $this->getJson($this->path('stock-valuation'));
        self::assertResponseIsSuccessful();
        foreach ($this->arrayAt($this->json(), 'lines') as $line) {
            self::assertIsArray($line);
            if ($this->laptopId === ($line['productId'] ?? null)) {
                return array_filter($line, \is_string(...), \ARRAY_FILTER_USE_KEY);
            }
        }
        self::fail('The valuation has no line for the product.');
    }

    private function onHand(string $locationId): string
    {
        $quantity = $this->em()->getConnection()->fetchOne('SELECT COALESCE(sum(quantity), 0)::numeric(14, 3)::text FROM stock_movement WHERE product_id = ? AND location_id = ?', [$this->laptopId, $locationId]);
        self::assertIsString($quantity);

        return $quantity;
    }

    private function site(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function establishmentId(): string
    {
        $this->getJson($this->path('stock-locations'));

        return $this->stringAt($this->jsonList()[0], 'establishmentId');
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
