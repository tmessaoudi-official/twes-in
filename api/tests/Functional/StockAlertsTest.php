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
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Alerts, not reports (docs/SPEC.md § 7): a count that found a difference, and stock that fell to its reorder point,
 * reach the people who keep the stock through the notification centre, as they happen.
 */
final class StockAlertsTest extends ApiTestCase
{
    private Company $company;
    private string $laptopId;
    private string $keeperId;
    private string $bossId;
    /** what the laptop is counted in, which every quantity told of it is said with */
    private string $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $this->unit = $piece->getName();
        $now = self::heldNow();
        $laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '900'), $piece, null, [], $now);
        $this->em()->persist($laptop);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        $this->laptopId = $laptop->getId()->toRfc4122();
        $this->keeperId = $this->createUser('keeper@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write', 'product.read', 'product.write'], 'keeper')->getId()->toRfc4122();
        $this->bossId = $this->createUser('boss@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'boss')->getId()->toRfc4122();
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['stock.read'], 'reader');
        $this->login('keeper@twes.local', 'password-1234');
    }

    public function testACountThatFoundADifferenceTellsTheOtherKeepersAndOneThatFoundNoneTellsNobody(): void
    {
        $site = $this->site();
        $this->movement('receive', $site, '10');
        self::assertSame([], $this->told('stock.count_difference'));

        $this->movement('count', $site, '10');
        self::assertSame([], $this->told('stock.count_difference'), 'a count that found what was expected has nothing to say');
        self::assertSame([], $this->effects('stock.count_difference'), 'nor to the person who counted');

        $this->movement('count', $site, '7');
        self::assertSame(['-3.000'], \array_map(static fn (mixed $effect): mixed => \is_array($effect) && \is_array($effect['params'] ?? null) ? $effect['params']['difference'] ?? null : null, $this->effects('stock.count_difference')), 'the person who counted hears what was booked');

        $told = $this->told('stock.count_difference');
        self::assertSame([$this->bossId], $this->recipients($told), 'the person who counted knows; the other keepers are told, a reader is not');
        $raw = $told[0]['payload'];
        self::assertIsString($raw);
        $payload = json_decode($raw, true);
        self::assertIsArray($payload);
        self::assertSame(['ART-001', '-3.000', $this->unit, $this->laptopId], [$payload['reference'], $payload['difference'], $payload['unit'] ?? null, $payload['product_id']]);
    }

    public function testStockThatFallsToItsReorderPointTellsAllTheKeepersOnceAndNotWhileItStaysThere(): void
    {
        $site = $this->site();
        $this->sendJson('PUT', $this->path('products/'.$this->laptopId.'/reorder-points/'.$this->establishmentId($site)), ['quantity' => '5', 'version' => $this->storedVersion('product', $this->laptopId)]);
        self::assertResponseIsSuccessful();
        $this->movement('receive', $site, '10');
        self::assertSame([], $this->told('stock.low'), 'above the point');

        $this->movement('count', $site, '5');
        $first = $this->told('stock.low');
        self::assertEqualsCanonicalizing([$this->keeperId, $this->bossId], $this->recipients($first), 'falling to the point tells every keeper, the one who counted too');

        $this->movement('count', $site, '3');
        self::assertCount(2, $this->told('stock.low'), 'already at or under the point: no second alert');

        $this->movement('receive', $site, '10');
        $this->movement('count', $site, '4');
        self::assertCount(4, $this->told('stock.low'), 'back above and under again is a new fall');
    }

    /** With no point of its own, a product falls to the company's default one where the company sets one, never otherwise. */
    public function testStockWithNoPointOfItsOwnFallsToTheCompanysDefaultPointOnlyOnceTheCompanySetsOne(): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.default_reorder_point', '4', self::heldNow()));
        $this->em()->flush();
        $site = $this->site();
        $this->movement('receive', $site, '10');
        $this->movement('count', $site, '4');
        self::assertSame([], $this->told('stock.low'), 'no point, a default quantity not switched on: nothing is told');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.default_reorder_point_applies', true, self::heldNow()));
        $this->em()->flush();
        $this->movement('receive', $site, '10');
        $this->movement('count', $site, '4');
        $told = $this->told('stock.low');
        self::assertEqualsCanonicalizing([$this->keeperId, $this->bossId], $this->recipients($told), 'falling to the company\'s point tells every keeper');
        $raw = $told[0]['payload'];
        self::assertIsString($raw);
        $payload = json_decode($raw, true);
        self::assertIsArray($payload);
        self::assertSame(['4.000', '4.000'], [$payload['on_hand'] ?? null, $payload['point'] ?? null], 'the point told is the company\'s');
    }

    /** A point set at or above what is on hand puts the product on « À surveiller » at once, which is said to whoever set it. */
    public function testAPointSetAtOrAboveTheStockSaysTheProductIsNowWatched(): void
    {
        $site = $this->site();
        $establishment = $this->establishmentId($site);
        $name = $this->em()->getConnection()->fetchOne('SELECT name FROM establishment WHERE id = ?', [$establishment]);
        $this->movement('receive', $site, '10');
        $point = fn (string $quantity) => $this->sendJson('PUT', $this->path('products/'.$this->laptopId.'/reorder-points/'.$establishment), ['quantity' => $quantity, 'version' => $this->storedVersion('product', $this->laptopId)]);

        $point('5');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->effects('stock.at_reorder_point'), 'above the point: not watched');

        $point('10');
        self::assertResponseIsSuccessful();
        self::assertSame([['kind' => 'stock.at_reorder_point', 'id' => $this->laptopId, 'params' => ['establishment' => $name]]], $this->effects('stock.at_reorder_point'), 'at the point: watched, and said');

        $this->movement('count', $site, '4');
        $point('6');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->effects('stock.at_reorder_point'), 'under the point, said again for the point written');

        $point('6');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->effects('stock.at_reorder_point'), 'the same point again writes nothing and says nothing');
    }

    public function testGoodsPutInQuarantineAreNoLongerOnHandSoMovingThemThereCanBeTheFall(): void
    {
        // 24 on the floor and a point of 10: putting 20 aside leaves 4 that can be sold, which is the fall (audit
        // 2026-10-06, D-3). A move between two places that sell is still no fall, and goods coming back are none either.
        $site = $this->site();
        $this->sendJson('PUT', $this->path('products/'.$this->laptopId.'/reorder-points/'.$this->establishmentId($site)), ['quantity' => '10', 'version' => $this->storedVersion('product', $this->laptopId)]);
        self::assertResponseIsSuccessful();
        $floor = $this->em()->find(StockLocation::class, Uuid::fromString($site));
        self::assertNotNull($floor);
        $now = self::heldNow();
        $rack = StockLocation::create($floor->getEstablishment(), $floor, StockLocationKind::Rack, 'R1', 'Rack 1', $now);
        $aside = StockLocation::create($floor->getEstablishment(), $floor, StockLocationKind::Quarantine, 'Q1', 'Retours', $now);
        $this->em()->persist($rack);
        $this->em()->persist($aside);
        $this->em()->flush();
        $this->movement('receive', $site, '24');

        $this->move($site, $rack->getId()->toRfc4122(), '20');
        self::assertSame([], $this->told('stock.low'), 'from the floor to the rack: still 24 to sell');

        $this->move($rack->getId()->toRfc4122(), $aside->getId()->toRfc4122(), '20');
        $told = $this->told('stock.low');
        self::assertCount(2, $told, 'twenty put aside leaves four to sell: every keeper is told');
        $payload = json_decode(\is_string($told[0]['payload']) ? $told[0]['payload'] : '', true);
        self::assertIsArray($payload);
        self::assertSame(['4.000', $this->unit], [$payload['on_hand'], $payload['unit'] ?? null]);

        $this->move($aside->getId()->toRfc4122(), $site, '5');
        self::assertCount(2, $this->told('stock.low'), 'goods coming back from quarantine are no fall');
    }

    /**
     * stock.quarantine_on_hand « counted »: where the company counts the goods it puts aside as on hand, putting them in
     * quarantine is no fall, and a point written under what the establishment holds, quarantine included, is not met.
     */
    public function testWhereTheCompanyCountsQuarantineOnHandGoodsPutAsideAreNoFall(): void
    {
        $site = $this->site();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.quarantine_on_hand', 'counted', self::heldNow()));
        $floor = $this->em()->find(StockLocation::class, Uuid::fromString($site));
        self::assertNotNull($floor);
        $aside = StockLocation::create($floor->getEstablishment(), $floor, StockLocationKind::Quarantine, 'Q1', 'Retours', self::heldNow());
        $this->em()->persist($aside);
        $this->em()->flush();
        $this->movement('receive', $site, '24');
        $this->move($site, $aside->getId()->toRfc4122(), '20');

        $this->sendJson('PUT', $this->path('products/'.$this->laptopId.'/reorder-points/'.$this->establishmentId($site)), ['quantity' => '10', 'version' => $this->storedVersion('product', $this->laptopId)]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->effects('stock.at_reorder_point'), 'twenty aside are still on hand: 24 is above the point');

        $this->move($site, $aside->getId()->toRfc4122(), '4');
        self::assertSame([], $this->told('stock.low'), 'all of it aside is still 24 on hand: no fall');
        $this->movement('count', $aside->getId()->toRfc4122(), '8');
        self::assertCount(2, $this->told('stock.low'), 'sixteen found missing in quarantine leaves 8: the fall, told to every keeper');
    }

    public function testACountOverSeveralPlacesIsJudgedWholeSoGoodsFoundOnAnotherShelfAreNoFall(): void
    {
        // Five counted missing on the floor and found on the rack is stock that did not fall: the alert reads the count
        // as a whole, not the floor alone before the rack is written (audit 2026-10-06, N-e).
        $site = $this->site();
        $this->sendJson('PUT', $this->path('products/'.$this->laptopId.'/reorder-points/'.$this->establishmentId($site)), ['quantity' => '5', 'version' => $this->storedVersion('product', $this->laptopId)]);
        self::assertResponseIsSuccessful();
        $floor = $this->em()->find(StockLocation::class, Uuid::fromString($site));
        self::assertNotNull($floor);
        $rack = StockLocation::create($floor->getEstablishment(), $floor, StockLocationKind::Rack, 'R1', 'Rack 1', self::heldNow());
        $this->em()->persist($rack);
        $this->em()->flush();
        $rackId = $rack->getId()->toRfc4122();
        $this->movement('receive', $site, '8');
        $this->movement('receive', $rackId, '2');

        $this->postJson($this->path('stock-counts'), ['productId' => $this->laptopId, 'parts' => [
            ['locationId' => $site, 'quantity' => '3'],
            ['locationId' => $rackId, 'quantity' => '7'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertSame([], $this->told('stock.low'), 'ten before, ten after: nothing fell');
        self::assertCount(2, $this->told('stock.count_difference'), 'each place that differed is still told, to the other keeper');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function recipients(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            self::assertIsString($row['recipient_id']);
            $ids[] = $row['recipient_id'];
        }

        return $ids;
    }

    /** @return list<array<string, mixed>> */
    private function told(string $type): array
    {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT recipient_id, payload FROM inbox_item WHERE type = :type ORDER BY recipient_id', ['type' => $type]);
    }

    private function movement(string $operation, string $locationId, string $quantity): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => $operation, 'productId' => $this->laptopId, 'locationId' => $locationId, 'quantity' => $quantity]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function move(string $from, string $to, string $quantity): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'move', 'productId' => $this->laptopId, 'locationId' => $from, 'toLocationId' => $to, 'quantity' => $quantity]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
    }

    private function site(): string
    {
        $this->getJson($this->path('stock-locations'));

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function establishmentId(string $locationId): string
    {
        $this->getJson($this->path('stock-locations'));
        foreach ($this->jsonList() as $location) {
            if ($locationId === $location['id']) {
                return $this->stringAt($location, 'establishmentId');
            }
        }
        self::fail('The location is not listed.');
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
