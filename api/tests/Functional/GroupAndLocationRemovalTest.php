<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A customer group or a stock location nothing names is deleted through the records engine, kept a day and put back
 * as it was: a group with the settings set for it, a location with the homes of the products kept there. One a
 * customer, a price list, an inner place or a movement still names is refused, naming each; the establishment's
 * default location is never deleted. The deletes that went for good are gone.
 */
final class GroupAndLocationRemovalTest extends ApiTestCase
{
    private Company $company;
    private string $establishmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        $this->establishmentId = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
    }

    public function testAnEmptyGroupGoesWithItsSettingsAndComesBackAsItWas(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'customer.remove']);
        $group = $this->aGroup('Détaillants');
        $this->em()->getConnection()->insert('setting', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'level' => 'customer_group', 'level_id' => SettingAddress::customerGroup($this->company, Uuid::fromString($group))->levelId, 'key' => 'customer.payment_terms_days', 'value' => '45', 'updated_at' => '2026-10-20 08:00:00']);
        $before = $this->groupRows($group);

        $removal = $this->removed('customer_group', $group);

        self::assertSame(['customer_group' => [], 'setting' => []], $this->groupRows($group));
        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->groupRows($group));
    }

    public function testAGroupACustomerOrAPriceListNamesIsRefusedAndKept(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'customer.remove']);
        $group = $this->aGroup('Grossistes');
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
        $this->em()->persist(Customer::create($company, 'CLI-0001', new CustomerProfile(CustomerKind::Individual, 'Amel'), $this->em()->find(CustomerGroup::class, Uuid::fromString($group)), $regime, [], self::heldNow()));
        $this->em()->flush();
        $connection = $this->em()->getConnection();
        $connection->insert('price_list', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'name' => 'Grossistes 2026', 'customer_group_id' => $group, 'is_active' => 'true', 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);

        $this->postJson($this->path('record-removals'), ['subject' => 'customer_group', 'ids' => [$group]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertEqualsCanonicalizing([
            ['table' => 'customer', 'column' => 'customer_group_id', 'count' => 1],
            ['table' => 'price_list', 'column' => 'customer_group_id', 'count' => 1],
        ], $this->usesOf($this->json()));
        self::assertSame(1, $connection->fetchOne('SELECT count(*) FROM customer_group WHERE id = ?', [$group]));
    }

    /** Whoever may write customers but not remove them meets the 404 a stranger would. */
    public function testDeletingAGroupTakesRemovingCustomers(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $group = $this->aGroup('Revendeurs');

        $this->postJson($this->path('record-removals'), ['subject' => 'customer_group', 'ids' => [$group]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer_group WHERE id = ?', [$group]));
    }

    public function testAnEmptyLocationGoesWithTheHomesKeptThereAndComesBackAsItWas(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove', 'product.read', 'product.write', 'product.remove']);
        $rack = $this->aLocation('R1', 'Rayon 1');
        $product = $this->aProduct('CLE-10');
        $this->em()->getConnection()->insert('product_home_location', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $product, 'location_id' => $rack, 'establishment_id' => $this->establishmentId, 'position' => 0, 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);
        $before = $this->locationRows($rack);
        self::assertCount(1, $before['product_home_location']);

        $removal = $this->removed('stock_location', $rack);

        self::assertSame(['stock_location' => [], 'product_home_location' => []], $this->locationRows($rack));
        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->locationRows($rack));
    }

    /**
     * The next place of a product takes the main role of one deleted, so a file's goods and the pickers still have one;
     * put back, the place finds its rank again, among what the product was given since too, but takes no main role a person
     * gave since.
     */
    public function testTheNextPlaceIsTheMainOneOnceTheMainOneIsDeletedUntilItComesBack(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove', 'product.read', 'product.write', 'product.remove']);
        [$r1, $r2, $r3, $r4] = [$this->aLocation('R1', 'Rayon 1'), $this->aLocation('R2', 'Rayon 2'), $this->aLocation('R3', 'Rayon 3'), $this->aLocation('R4', 'Rayon 4')];
        [$product, $beside] = [$this->aProduct('CLE-12'), $this->aProduct('CLE-13')];
        $this->keptAt($product, [$r1, $r2, $r3]);
        $this->keptAt($beside, [$r3, $r1]);

        $first = $this->removed('stock_location', $r1);
        self::assertSame([['R2', 0, true], ['R3', 1, false]], $this->placesOf($product));
        self::assertSame([['R3', 0, true]], $this->placesOf($beside));

        $this->postJson($this->path("record-removals/$first/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame([['R1', 0, true], ['R2', 1, false], ['R3', 2, false]], $this->placesOf($product));
        self::assertSame([['R3', 0, true], ['R1', 1, false]], $this->placesOf($beside));

        $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$r1, $r2]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $both = $this->stringAt($this->json(), 'id');
        self::assertSame([['R3', 0, true]], $this->placesOf($product));
        $this->keptAt($product, [$r3, $r4]);
        $this->postJson($this->path("record-removals/$both/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame([['R1', 0, true], ['R2', 1, false], ['R3', 2, false], ['R4', 3, false]], $this->placesOf($product));

        $again = $this->removed('stock_location', $r1);
        $this->keptAt($product, [$r4, $r2]);
        $this->postJson($this->path("record-removals/$again/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame([['R4', 0, true], ['R1', 1, false], ['R2', 2, false]], $this->placesOf($product), 'a place made the main one since stays so');
    }

    public function testALocationHoldingAPlaceOrMovedThroughIsRefusedAndTheDefaultOneIsNeverDeleted(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove', 'product.read', 'product.write', 'product.remove']);
        $zone = $this->aLocation('Z1', 'Zone 1');
        $this->aLocation('R1', 'Rayon 1', $zone);
        $quay = $this->aLocation('Q1', 'Quai');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->aProduct('CLE-11'), 'locationId' => $quay, 'quantity' => '1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$zone]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['table' => 'stock_location', 'column' => 'parent_id', 'count' => 1]], $this->usesOf($this->json()));

        $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$quay]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['table' => 'stock_movement', 'column' => 'location_id', 'count' => 1]], $this->usesOf($this->json()));

        $default = $this->em()->getConnection()->fetchOne('SELECT id FROM stock_location WHERE company_id = ? AND is_default', [$this->companyId()]);
        self::assertIsString($default);
        $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$default]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the default location is no record a person deletes');
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_location WHERE id IN (?, ?, ?)', [$zone, $quay, $default]));
    }

    /** Whoever may only read stock meets the 404 a stranger would. */
    public function testDeletingALocationTakesWritingStock(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $rack = $this->aLocation('R2', 'Rayon 2');
        $this->createUser('reader@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'stock.read'], 'reader');
        $this->login('reader@twes.local', 'password-1234');

        $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$rack]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_location WHERE id = ?', [$rack]));
    }

    public function testTheDeletesThatWentForGoodAreGone(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'customer.remove', 'stock.read', 'stock.write']);
        $group = $this->aGroup('Particuliers');
        $rack = $this->aLocation('R3', 'Rayon 3');

        $this->sendJson('DELETE', $this->path("customer-groups/$group"));
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->sendJson('DELETE', $this->path("stock-locations/$rack"));
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer_group WHERE id = ?', [$group]));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_location WHERE id = ?', [$rack]));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function groupRows(string $group): array
    {
        $connection = $this->em()->getConnection();

        return [
            'customer_group' => $connection->fetchAllAssociative('SELECT * FROM customer_group WHERE id = ?', [$group]),
            'setting' => $connection->fetchAllAssociative("SELECT * FROM setting WHERE level = 'customer_group' AND level_id = ? ORDER BY id", [SettingAddress::customerGroup($this->company, Uuid::fromString($group))->levelId]),
        ];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function locationRows(string $location): array
    {
        $connection = $this->em()->getConnection();

        return [
            'stock_location' => $connection->fetchAllAssociative('SELECT * FROM stock_location WHERE id = ?', [$location]),
            'product_home_location' => $connection->fetchAllAssociative('SELECT * FROM product_home_location WHERE location_id = ? ORDER BY id', [$location]),
        ];
    }

    /**
     * @param array<string, mixed> $refusal
     *
     * @return array<mixed>
     */
    private function usesOf(array $refusal): array
    {
        $records = $this->arrayAt($refusal, 'records');
        self::assertIsArray($records[0] ?? null);
        /** @var array<string, mixed> $record */
        $record = $records[0];

        return $this->arrayAt($record, 'uses');
    }

    private function aGroup(string $name): string
    {
        $this->postJson($this->path('customer-groups'), ['name' => $name, 'description' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function aLocation(string $code, string $name, ?string $parentId = null): string
    {
        $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->establishmentId, 'parentId' => $parentId, 'kind' => 'zone', 'code' => $code, 'name' => $name]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function aProduct(string $reference): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->em()->find(Company::class, $this->company->getId()) ?? $this->company, $reference, new ProductDetails($reference, null, ProductKind::Goods, '10'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    /** @param list<string> $locations the main one first */
    private function keptAt(string $product, array $locations): void
    {
        $this->sendJson('PUT', $this->path("products/$product/home-locations/{$this->establishmentId}"), ['locationIds' => $locations, 'version' => $this->storedVersion('product', $product)]);
        self::assertResponseIsSuccessful();
    }

    /** @return list<array{mixed, mixed, mixed}> each place the product is kept at, in order: its code, its rank, whether it is the main one */
    private function placesOf(string $product): array
    {
        $this->getJson($this->path("products/$product/home-locations"));
        self::assertResponseIsSuccessful();

        return \array_map(static fn (array $home): array => [$home['locationCode'] ?? null, $home['position'] ?? null, $home['main'] ?? null], $this->jsonList());
    }

    private function removed(string $subject, string $id): string
    {
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('shop@twes.local', 'password-1234', $this->company, ['company.read', ...$permissions], 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->companyId().'/'.$rest;
    }
}
