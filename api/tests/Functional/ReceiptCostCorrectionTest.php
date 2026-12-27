<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Corriger le coût »: a receipt's unit cost typed wrong is put right by whoever reads costs, whatever left since. The
 * share of the goods gone goes to the cost of sales, what is left is worth the right cost, and the cost it replaces stays
 * readable with who typed it.
 */
final class ReceiptCostCorrectionTest extends ApiTestCase
{
    private const array KEEPER = ['company.read', 'stock.read', 'stock.write', 'product.read', 'product.cost.read'];

    private Company $company;
    private string $productId;
    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $product = Product::create($this->company, 'PER-08', new ProductDetails('Perceuse', null, ProductKind::Goods, '250', '5'), $piece, null, [], $now);
        $this->em()->persist($product);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'stock.cost_on_receive', 'average', $now));
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
        $shop = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0];
        $this->site = static::getContainer()->get(ManageStockLocations::class)->defaultOf($shop)->getId()->toRfc4122();
        $this->createUser('stock@twes.local', 'password-1234', $this->company, self::KEEPER, 'keeper');
        $this->createUser('patron@twes.local', 'password-1234', $this->company, self::KEEPER, 'patron');
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, ['company.read', 'stock.read', 'stock.write'], 'counter');
        $this->login('stock@twes.local', 'password-1234');
    }

    /** 10 received at 80 for 8, 5 gone: at 8 the five left are worth 40, and the 360 too many goes back to the sales. */
    public function testACostTypedWrongIsPutRightAfterSomeOfTheGoodsLeft(): void
    {
        $receipt = $this->received('10', '80');
        $this->lost('5');

        $this->login('patron@twes.local', 'password-1234');
        $this->getJson($this->costOf($receipt));
        self::assertResponseIsSuccessful();
        self::assertSame(['80.0000', 'Stock', []], [$this->json()['unitCost'], $this->json()['typedBy'], $this->json()['corrections']]);

        $this->correct($receipt, '8', '80.0000');
        self::assertResponseIsSuccessful();
        self::assertSame(
            [['kind' => 'stock.late_cost_entered', 'id' => $this->productId, 'params' => ['costOfSales' => '-360.0000', 'costBefore' => '80.0000', 'cost' => '8.0000']]],
            $this->effects('stock.late_cost_entered'),
        );
        self::assertEquals(40, $this->worth(), 'the five left are worth what they cost');
        self::assertSame('8.0000', $this->productCost());

        $this->getJson($this->costOf($receipt));
        self::assertSame(['8.0000', 'Patron'], [$this->json()['unitCost'], $this->json()['typedBy']]);
        $corrections = $this->arrayAt($this->json(), 'corrections');
        self::assertCount(1, $corrections);
        self::assertIsArray($corrections[0]);
        self::assertSame(['80.0000', 'Stock', 'Patron'], [$corrections[0]['unitCost'], $corrections[0]['typedBy'], $corrections[0]['replacedBy']], 'the cost it replaced and who typed it');
    }

    /** Put right a second time, on what the first correction left; each cost replaced stays, the latest first. */
    public function testItIsPutRightAgainAndEveryCostItReplacedStays(): void
    {
        $receipt = $this->received('10', '80');
        $this->lost('5');
        $this->correct($receipt, '9', '80.0000');
        self::assertResponseIsSuccessful();
        $this->correct($receipt, '8', '9.0000');
        self::assertResponseIsSuccessful();

        self::assertEquals(40, $this->worth());
        $this->getJson($this->costOf($receipt));
        self::assertSame(['9.0000', '80.0000'], array_column($this->arrayAt($this->json(), 'corrections'), 'unitCost'));
    }

    /** Nothing gone since: nothing goes to the cost of sales, and the cost replaced is kept all the same. */
    public function testWithEveryUnitStillThereTheStockAloneIsRevalued(): void
    {
        $receipt = $this->received('10', '80');
        $this->correct($receipt, '8', '80.0000');
        self::assertResponseIsSuccessful();

        self::assertEquals(80, $this->worth());
        $this->getJson($this->costOf($receipt));
        self::assertSame(['80.0000'], array_column($this->arrayAt($this->json(), 'corrections'), 'unitCost'));
    }

    /** A receipt valued at the average, nobody having typed its cost, takes one the same way. */
    public function testAReceiptNobodyCostedTakesItsCost(): void
    {
        $receipt = $this->received('10', null);
        $this->getJson($this->costOf($receipt));
        self::assertSame(['5.0000', null], [$this->json()['unitCost'], $this->json()['typedBy']]);
        $this->correct($receipt, '8', '5.0000');
        self::assertResponseIsSuccessful();
        self::assertEquals(80, $this->worth());
    }

    /** Taken back after a correction, the receipt leaves at the cost it was put right to: nothing is left worth anything. */
    public function testAReceiptPutRightThenTakenBackLeavesNothing(): void
    {
        $receipt = $this->received('10', '80');
        $this->correct($receipt, '8', '80.0000');
        $this->postJson($this->path("stock-movements/$receipt/reversal"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertEquals(0, $this->worth());

        $this->correct($receipt, '9', '8.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => '', 'reason' => 'receipt_taken_back', 'params' => []]], $this->refusals());
    }

    /** What an import wrote and its undo took back stands no more; put back from the bin, it takes a cost again. */
    public function testAReceiptItsImportTookBackTakesNoCostUntilItIsPutBack(): void
    {
        foreach (['80', null] as $typed) {
            $receipt = $this->received('10', $typed);
            if (null === $typed) {
                $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET cost_to_complete = true WHERE id = ?', [$receipt]);
            }
            $this->em()->clear();
            $kept = $this->em()->find(StockMovement::class, $receipt);
            self::assertNotNull($kept);
            $undone = StockMovement::reversal($kept, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, self::heldNow());
            $this->em()->wrapInTransaction(static fn (EntityManagerInterface $manager) => $manager->persist($undone));

            $this->give($receipt, null === $typed);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame([['propertyPath' => '', 'reason' => 'receipt_taken_back', 'params' => []]], $this->refusals());

            $undone = $this->em()->find(StockMovement::class, $undone->getId());
            self::assertNotNull($undone);
            $redone = StockMovement::reversal($undone, StockMovement::SOURCE_IMPORT_REDO, $undone->getSourceId() ?? Uuid::v7(), null, self::heldNow());
            $this->em()->wrapInTransaction(static fn (EntityManagerInterface $manager) => $manager->persist($redone));
            $this->give($receipt, null === $typed);
            self::assertResponseIsSuccessful();
        }
    }

    /** Its cost entered for the first time, or put right. */
    private function give(string $receipt, bool $late): void
    {
        if ($late) {
            $this->postJson($this->costOf($receipt), ['unitCost' => '8']);

            return;
        }
        $this->correct($receipt, '8', '80.0000');
    }

    public function testWhatCannotBePutRightIsRefusedWithItsReason(): void
    {
        $receipt = $this->received('10', '80');

        $this->correct($receipt, '9', '79.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'somebody put it right meanwhile');
        self::assertSame([['propertyPath' => '', 'reason' => 'receipt_cost_changed', 'params' => []]], $this->refusals());
        $this->correct($receipt, '80', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['receipt_cost_same', []], $this->refusalOf('unitCost'));
        $this->correct($receipt, '8x', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['invalid_price', []], $this->refusalOf('unitCost'));

        $loss = $this->lost('1');
        $this->correct($loss, '9', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'only a receipt has a cost to put right');
        $this->getJson($this->costOf($loss));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->login('clerk@twes.local', 'password-1234');
        $waiting = $this->received('2', null);
        $this->getJson($this->costOf($receipt));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'whoever reads no cost is told of none');
        $this->correct($receipt, '9', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->login('stock@twes.local', 'password-1234');
        $this->correct($waiting, '9', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => '', 'reason' => 'receipt_cost_waited', 'params' => []]], $this->refusals());

        $other = $this->createCompany('Globex')->getId()->toRfc4122();
        $this->sendJson('PUT', "/api/companies/$other/stock-movements/$receipt/cost", ['unitCost' => '9', 'replaces' => '80.0000']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertEquals('80.0000', $this->em()->getConnection()->fetchOne('SELECT unit_cost FROM stock_movement WHERE id = ?', [$receipt]), 'nothing was written');
    }

    /** The books closed on the day it came in, its worth is what they were closed on. */
    public function testAReceiptOfAClosedPeriodKeepsItsCost(): void
    {
        $receipt = $this->received('10', '80');
        $this->em()->getConnection()->executeStatement('UPDATE company SET closed_through = ? WHERE id = ?', [self::dayOf($this->company, '-1 day'), $this->company->getId()->toRfc4122()]);
        $this->em()->getConnection()->executeStatement("UPDATE stock_movement SET at = at - INTERVAL '3 days' WHERE id = ?", [$receipt]);
        $this->em()->clear();

        $this->correct($receipt, '8', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['receipt_period_closed', []], $this->refusalOf(''));
        self::assertEquals(800, $this->worth());
    }

    /** Its goods are another product's since: that product's stock is counted and valued there. */
    public function testAReceiptOfAProductMergedAwayIsRefused(): void
    {
        $receipt = $this->received('10', '80');
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $kept = Product::create($this->em()->find(Company::class, $this->company->getId()) ?? $this->company, 'PER-09', new ProductDetails('Perceuse 2', null, ProductKind::Goods, '250', '5'), $unit, null, [], self::heldNow());
        $this->em()->persist($kept);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE product SET merged_into_id = ?, is_active = false WHERE id = ?', [$kept->getId()->toRfc4122(), $this->productId]);
        $this->em()->clear();

        $this->correct($receipt, '8', '80.0000');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => '', 'reason' => 'receipt_product_merged', 'params' => ['reference' => 'PER-08', 'kept' => 'PER-09']]], $this->refusals());
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET cost_to_complete = true, cost_typed = false WHERE id = ?', [$receipt]);
        $this->em()->clear();
        $this->postJson($this->costOf($receipt), ['unitCost' => '8']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'nor its first cost, entered late');
    }

    private function received(string $quantity, ?string $unitCost): string
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->site, 'quantity' => $quantity] + (null === $unitCost ? [] : ['unitCost' => $unitCost]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function lost(string $quantity): string
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->productId, 'locationId' => $this->site, 'quantity' => $quantity, 'reason' => 'broken', 'note' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function correct(string $receipt, string $unitCost, string $replaces): void
    {
        $this->sendJson('PUT', $this->costOf($receipt), ['unitCost' => $unitCost, 'replaces' => $replaces]);
    }

    private function costOf(string $receipt): string
    {
        return $this->path("stock-movements/$receipt/cost");
    }

    private function worth(): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT SUM(quantity * unit_cost + COALESCE(revaluation, 0)) FROM stock_movement WHERE product_id = ? AND unit_cost IS NOT NULL', [$this->productId]);
    }

    private function productCost(): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE id = ?', [$this->productId]);
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$rest;
    }
}
