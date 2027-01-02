<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Infrastructure\Realtime\LiveChangesAnswer;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesMovedDocuments;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Effacer des données », its « Stock remis à zéro »: every quantity goes to zero by a count, no movement is taken away,
 * and the undo takes each count back by its opposite, at what the goods left at, so that what moved meanwhile stands.
 */
final class DataErasureStockTest extends ApiTestCase
{
    use MakesMovedDocuments;

    private const string PASSWORD = 'password-1234';

    private Company $company;
    /** @var array<string, string> each product's id by its reference */
    private array $ids = [];
    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->stocked('Quincaillerie');
        foreach (['VIS' => ProductTracking::None, 'CLOU' => ProductTracking::None, 'SCIE' => ProductTracking::Serial] as $reference => $tracking) {
            $this->ids[$reference] = $this->aProduct($this->company, $reference, $tracking);
        }
        $this->createUser('owner@twes.local', self::PASSWORD, $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        $this->stepUp(self::PASSWORD);
        $this->getJson($this->path('stock-locations'));
        $this->site = $this->stringAt($this->jsonList()[0], 'id');
    }

    public function testEveryQuantityIsCountedToZeroItsHistoryKeptAndTheUndoGivesBackTheQuantitiesAndTheirWorth(): void
    {
        $shelf = $this->made('stock-locations', ['establishmentId' => $this->establishment(), 'parentId' => $this->site, 'kind' => 'zone', 'code' => 'RAYON-1', 'name' => 'Rayon 1']);
        $this->receive('VIS', '10', '2');
        $this->receive('VIS', '5', '3.5', $shelf);
        $this->receive('CLOU', '4', '7');
        $this->move('loss', 'CLOU', '4', ['reason' => 'broken']);
        $this->receive('SCIE', '1', '50', lot: 'SN-1');
        $written = $this->movements();
        $worth = $this->worth();
        self::assertSame(['SCIE' => ['1.000', '50.0000000'], 'VIS' => ['15.000', '37.5000000']], $worth);

        $this->moveClock('+1 minute');
        self::assertSame(['products' => 2], $this->previewOf());
        self::assertSame($written, $this->movements(), 'counted without touching anything');
        $erasure = $this->reset();

        self::assertSame(['stock_reset' => ['products' => 2]], $erasure['counts']);
        self::assertSame(['stock'], $erasure['kinds']);
        self::assertStringContainsString('stock', (string) $this->client->getResponse()->headers->get(LiveChangesAnswer::HEADER));
        self::assertSame([], $this->worth(), 'nothing is held, and nothing is worth anything');
        self::assertSame($written, \array_slice($this->movements(), 0, \count($written)), 'the history stays as it was');
        self::assertSame([['count', 'SCIE', '-1.000'], ['count', 'VIS', '-10.000'], ['count', 'VIS', '-5.000']], $this->writtenAfter($written), 'one count a line that held something');

        $this->undone($erasure);
        self::assertSame($worth, $this->worth());
        self::assertSame([['reversal', 'SCIE', '1.000'], ['reversal', 'VIS', '5.000'], ['reversal', 'VIS', '10.000']], \array_slice($this->writtenAfter($written), 3));
        self::assertSame(['10.000', '5.000'], [$this->onHand('VIS', $this->site), $this->onHand('VIS', $shelf)], 'each where it was');
    }

    /**
     * Sold beyond the zero, as a sale may be, and received meanwhile: the undo gives back what the count took, not the
     * figure it had found, and what is left is worth what it cost.
     */
    public function testWhatMovedSinceStandsOnceItIsUndone(): void
    {
        $this->receive('VIS', '10', '2');
        $this->moveClock('+1 minute');
        $erasure = $this->reset();
        $this->moveClock('+2 minutes');
        $product = $this->em()->find(Product::class, $this->ids['VIS']) ?? self::fail('the product vanished');
        $place = $this->em()->find(StockLocation::class, $this->site) ?? self::fail('the place vanished');
        $sale = StockMovement::sale($product, $place, '1', $this->anInvoiceAt($place), self::heldNow());
        self::inATransaction(static fn () => static::getContainer()->get(StockMovementRepository::class)->save($sale));
        $this->receive('CLOU', '3', '7');

        $this->undone($erasure);

        self::assertSame(['CLOU' => ['3.000', '21.0000000'], 'VIS' => ['9.000', '18.0000000']], $this->worth());
    }

    /** A place short of goods is counted to zero as well, and the undo leaves it as short as it was. */
    public function testAPlaceBelowNothingIsCountedToZeroToo(): void
    {
        $this->receive('VIS', '2', '2');
        $this->em()->getConnection()->executeStatement("UPDATE stock_movement SET quantity = -3, kind = 'out', source_type = 'invoice', source_id = gen_random_uuid() WHERE product_id = ?", [$this->ids['VIS']]);
        $this->moveClock('+1 minute');
        self::assertSame(1, $this->soldWithoutStock());
        $erasure = $this->reset();
        self::assertSame(['0.000', 0], [$this->onHand('VIS', $this->site), $this->soldWithoutStock()], 'a count settles what was sold without stock');

        $this->undone($erasure);
        self::assertSame(['-3.000', 1], [$this->onHand('VIS', $this->site), $this->soldWithoutStock()], 'taken back, it settles nothing');
    }

    /** A product the shop no longer keeps stock of still holds what it held: its quantity goes to zero with the others. */
    public function testAProductWhoseStockIsNoLongerKeptGoesToZeroToo(): void
    {
        $this->receive('VIS', '2', '2');
        $this->em()->getConnection()->executeStatement("UPDATE setting SET value = 'false' WHERE company_id = ? AND key = 'article.stock_tracking'", [$this->company->getId()->toRfc4122()]);
        $this->moveClock('+1 minute');
        $this->reset();
        self::assertSame('0.000', $this->onHand('VIS', $this->site));
    }

    public function testAnotherCompanysStockIsLeftAlone(): void
    {
        $other = $this->stocked('Voisin');
        $connection = $this->em()->getConnection();
        $product = $this->aProduct($other, 'VIS', ProductTracking::None);
        $this->receive('VIS', '10', '2');
        $place = Uuid::v7()->toRfc4122();
        $connection->executeStatement(
            'INSERT INTO stock_location SELECT (jsonb_populate_record(l, jsonb_build_object(\'id\', ?::text, \'company_id\', e.company_id, \'establishment_id\', e.id))).* FROM stock_location l, establishment e WHERE l.id = ? AND e.company_id = ?',
            [$place, $this->site, $other->getId()->toRfc4122()],
        );
        $connection->executeStatement(
            "INSERT INTO stock_movement (id, company_id, product_id, location_id, kind, quantity, source_type, at) VALUES (gen_random_uuid(), ?, ?, ?, 'in', 6, 'receipt', ?)",
            [$other->getId()->toRfc4122(), $product, $place, self::apiNow()],
        );

        $this->reset();

        self::assertSame(['6.000'], $connection->fetchFirstColumn('SELECT SUM(quantity)::text FROM stock_movement WHERE company_id = ?', [$other->getId()->toRfc4122()]));
        self::assertSame(['0.000'], $connection->fetchFirstColumn('SELECT SUM(quantity)::text FROM stock_movement WHERE company_id = ?', [$this->company->getId()->toRfc4122()]));
    }

    public function testAProductCountedSinceKeepsItsCountAndNothingComesBack(): void
    {
        $this->receive('CLOU', '4', '7');
        $this->receive('VIS', '10', '2');
        $this->moveClock('+1 minute');
        $erasure = $this->reset();
        $this->moveClock('+2 minutes');
        $this->move('count', 'VIS', '8');

        $this->refusedUndo($erasure, ['error' => 'erasure_stock_counted_since', 'reference' => 'VIS', 'place' => $this->siteCode()]);
        self::assertSame(['0.000', '8.000'], [$this->onHand('CLOU', $this->site), $this->onHand('VIS', $this->site)], 'all or nothing');
    }

    public function testAProductMergedSinceIsNotGivenItsGoodsBack(): void
    {
        $this->receive('VIS', '10', '2');
        $this->moveClock('+1 minute');
        $erasure = $this->reset();
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->ids['CLOU'], 'ids' => [$this->ids['VIS']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        $this->refusedUndo($erasure, ['error' => 'erasure_stock_product_merged', 'reference' => 'VIS', 'place' => $this->siteCode()]);
    }

    /** The piece was received again meanwhile: given back, it would be in stock twice. */
    public function testASerialNumberBackInStockSinceIsNotGivenBackASecondTime(): void
    {
        $this->receive('SCIE', '1', '50', lot: 'SN-1');
        $this->moveClock('+1 minute');
        $erasure = $this->reset();
        $this->receive('SCIE', '1', '50', lot: 'SN-1');

        $this->refusedUndo($erasure, ['error' => 'erasure_stock_serial_back', 'reference' => 'SCIE', 'place' => $this->siteCode(), 'serial' => 'SN-1']);
    }

    public function testOnceItsDayIsClosedTheResetIsNotUndone(): void
    {
        $this->receive('VIS', '10', '2');
        $erasure = $this->reset();
        $day = self::dayOf($this->company);
        // Closed the morning after, within the day the undo is offered: written straight, a session not outliving a held clock moved that far.
        $this->em()->getConnection()->executeStatement('UPDATE company SET closed_through = ? WHERE id = ?', [$day, $this->company->getId()->toRfc4122()]);

        $this->refusedUndo($erasure, ['error' => 'erasure_stock_period_closed', 'day' => $day]);
    }

    /** Taken back, the reset's counts are read as never made: they neither settle a sale nor stand on a receipt. */
    public function testOnceUndoneItsCountsStandOnNothing(): void
    {
        $receipt = $this->receive('VIS', '10', '2');
        $this->moveClock('+1 minute');
        $erasure = $this->reset();
        $this->moveClock('+2 minutes');
        $this->undone($erasure);

        $this->postJson($this->path("stock-movements/$receipt/reversal"), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame('0.000', $this->onHand('VIS', $this->site));
    }

    /** Erased together, a product that held goods is switched off, its movements naming it, and both come back. */
    public function testWithTheProductsErasedTooWhatHeldGoodsIsSwitchedOffAndComesBackWithThem(): void
    {
        $this->receive('VIS', '10', '2');
        $this->moveClock('+1 minute');
        $erasure = $this->erased(['products', 'stock_reset']);
        self::assertEquals(['products' => ['products' => 2, 'archived' => 1, 'price_lists' => 0], 'stock_reset' => ['products' => 1]], $erasure['counts']);
        self::assertSame('0.000', $this->onHand('VIS', $this->site));

        $this->undone($erasure);
        self::assertSame('10.000', $this->onHand('VIS', $this->site));
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM product WHERE is_active AND company_id = ?', [$this->company->getId()->toRfc4122()]));
    }

    private function stocked(string $name): Company
    {
        $company = $this->createCompany($name);
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();

        return $company;
    }

    private function aProduct(Company $company, string $reference, ProductTracking $tracking): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId()) ?? self::fail('no unit');
        $owner = $this->em()->find(Company::class, $company->getId()) ?? self::fail('the company vanished');
        $product = Product::create($owner, $reference, new ProductDetails($reference, null, ProductKind::Goods, '120', '3'), $unit, null, [], self::heldNow());
        $product->track($tracking, self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function receive(string $reference, string $quantity, string $cost, ?string $place = null, ?string $lot = null): string
    {
        return $this->move('receive', $reference, $quantity, ['unitCost' => $cost, 'locationId' => $place ?? $this->site, ...(null === $lot ? [] : ['lotCode' => $lot])]);
    }

    /** @param array<string, mixed> $more */
    private function move(string $operation, string $reference, string $quantity, array $more = []): string
    {
        return $this->made('stock-movements', ['operation' => $operation, 'productId' => $this->ids[$reference], 'locationId' => $this->site, 'quantity' => $quantity, ...$more]);
    }

    /** @param array<string, mixed> $body */
    private function made(string $resource, array $body): string
    {
        $this->postJson($this->path($resource), $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array<string, mixed> */
    private function previewOf(): array
    {
        $this->getJson($this->path('data-erasure?parts[]=stock_reset'));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $part = $this->arrayAt($this->json(), 'parts')[0] ?? null;
        self::assertIsArray($part);
        self::assertSame('stock_reset', $part['part'] ?? null);
        self::assertIsArray($part['counts'] ?? null);

        /** @var array<string, mixed> $counts */
        $counts = $part['counts'];

        return $counts;
    }

    /** @return array<string, mixed> */
    private function reset(): array
    {
        return $this->erased(['stock_reset']);
    }

    /**
     * @param list<string> $parts
     *
     * @return array<string, mixed>
     */
    private function erased(array $parts): array
    {
        $this->sendJson('POST', $this->path('data-erasures'), ['parts' => $parts], server: ['HTTP_X_TAB' => 'tab-1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->json();
    }

    /** @param array<string, mixed> $erasure */
    private function undone(array $erasure): void
    {
        $this->postJson($this->path('data-erasures/'.$this->stringAt($erasure, 'id').'/undo'), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed>  $erasure
     * @param array<string, string> $why
     */
    private function refusedUndo(array $erasure, array $why): void
    {
        $id = $this->stringAt($erasure, 'id');
        $before = $this->movements();
        $this->postJson($this->path("data-erasures/$id/undo"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $this->client->getResponse()->getContent());
        self::assertSame($why, $this->json());
        self::assertSame($before, $this->movements(), 'nothing came back');
        self::assertSame('pending', $this->em()->getConnection()->fetchOne('SELECT state FROM data_erasure WHERE id = ?', [$id]), 'it may still be undone once the way is clear');
    }

    private function establishment(): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT establishment_id::text FROM stock_location WHERE id = ?', [$this->site]);
        self::assertIsString($id);

        return $id;
    }

    private function soldWithoutStock(): int
    {
        $this->getJson($this->path('stock-movements?withoutStock=yes'));
        self::assertResponseIsSuccessful();

        return \count($this->jsonList());
    }

    private function siteCode(): string
    {
        $code = $this->em()->getConnection()->fetchOne('SELECT code FROM stock_location WHERE id = ?', [$this->site]);
        self::assertIsString($code);

        return $code;
    }

    private function onHand(string $reference, string $place): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(quantity), 0)::numeric(14, 3)::text FROM stock_movement WHERE product_id = ? AND location_id = ?', [$this->ids[$reference], $place]);
        self::assertIsString($sum);

        return $sum;
    }

    /** @return list<array<string, mixed>> every movement of the company, as written */
    private function movements(): array
    {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM stock_movement WHERE company_id = ? ORDER BY at, id', [$this->company->getId()->toRfc4122()]);
    }

    /**
     * @param list<array<string, mixed>> $written
     *
     * @return list<array{string, string, string}> source, product and quantity of each movement since, in the order of the products
     */
    private function writtenAfter(array $written): array
    {
        $names = array_flip($this->ids);

        $after = \array_map(static fn (array $row): array => [
            \is_string($row['source_type']) ? $row['source_type'] : '',
            $names[\is_string($row['product_id']) ? $row['product_id'] : ''] ?? '',
            \is_string($row['quantity']) ? $row['quantity'] : '',
        ], \array_slice($this->movements(), \count($written)));
        sort($after);

        return $after;
    }

    /** @return array<string, array{string, string}> what each product holding something holds and is worth */
    private function worth(): array
    {
        $rows = $this->em()->getConnection()->fetchAllAssociative(
            'SELECT p.reference, SUM(m.quantity)::text AS held, SUM(m.quantity * m.unit_cost + COALESCE(m.revaluation, 0))::numeric(30, 7)::text AS amount
               FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE m.company_id = ? GROUP BY p.reference HAVING SUM(m.quantity) <> 0 OR SUM(m.quantity * m.unit_cost + COALESCE(m.revaluation, 0)) <> 0 ORDER BY p.reference',
            [$this->company->getId()->toRfc4122()],
        );
        $worth = [];
        foreach ($rows as $row) {
            self::assertIsString($row['reference']);
            self::assertIsString($row['held']);
            self::assertIsString($row['amount']);
            $worth[$row['reference']] = [$row['held'], $row['amount']];
        }

        return $worth;
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
