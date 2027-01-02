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
use App\Module\PriceLists\Domain\Model\PriceList;
use App\Module\PriceLists\Domain\Repository\PriceListRepository;
use App\Module\PriceLists\Infrastructure\Module\PriceListsModule;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Shared\Application\ListLimits;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class PriceListsTest extends ApiTestCase
{
    private Company $company;
    private string $screw;
    private string $nut;
    private string $theirProduct;
    private string $group;
    private string $customer;
    private string $otherCustomer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $now = self::heldNow();
        $units = static::getContainer()->get(UnitRepository::class);
        $piece = $units->ofCodeInCompany('C62', $this->company->getId());
        $theirPiece = $units->ofCodeInCompany('C62', $globex->getId());
        self::assertNotNull($piece);
        self::assertNotNull($theirPiece);
        $screw = Product::create($this->company, 'ART-001', new ProductDetails('Vis', null, ProductKind::Goods, '1250'), $piece, null, [], $now);
        $nut = Product::create($this->company, 'ART-002', new ProductDetails('Écrou', null, ProductKind::Goods, '300'), $piece, null, [], $now);
        $theirs = Product::create($globex, 'ART-009', new ProductDetails('Boulon', null, ProductKind::Goods, '5'), $theirPiece, null, [], $now);
        $group = CustomerGroup::create($this->company, 'Revendeurs', null, $now);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Maison Durand'), $group, $regime, [], $now);
        $other = Customer::create($this->company, 'CLI-0002', new CustomerProfile(CustomerKind::Individual, 'Amel'), null, $regime, [], $now);
        foreach ([$screw, $nut, $theirs, $group, $customer, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        [$this->screw, $this->nut, $this->theirProduct, $this->group, $this->customer, $this->otherCustomer] = \array_map(
            static fn (object $entity): string => $entity->getId()->toRfc4122(),
            [$screw, $nut, $theirs, $group, $customer, $other],
        );
    }

    public function testAWriterCreatesReadsRevisesAndDeletesAListWithItsPrices(): void
    {
        // Putting it back goes through the company's bin, which every role reads.
        $this->signedIn(['company.read', 'product.read', 'product.write', 'product.remove']);

        $this->postJson($this->lists(), ['name' => 'Revendeurs', 'customerGroupId' => $this->group, 'validFrom' => '2026-10-01', 'items' => [
            ['productId' => $this->screw, 'minQuantity' => '10', 'unitPriceNet' => '11.5'],
            ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '12'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $this->json();
        $id = $this->stringAt($created, 'id');
        self::assertSame([$this->group, '2026-10-01', true, 2], [$created['customerGroupId'], $created['validFrom'], $created['isActive'], $created['itemCount']]);

        $this->getJson($this->lists($id));
        $rows = [];
        foreach ($this->arrayAt($this->json(), 'items') as $row) {
            self::assertIsArray($row);
            $rows[] = [$row['productReference'], $row['productName'], $row['minQuantity'], $row['unitPriceNet']];
        }
        sort($rows);
        self::assertSame([['ART-001', 'Vis', '1.000', '12.0000'], ['ART-001', 'Vis', '10.000', '11.5000']], $rows);

        $this->getJson($this->lists());
        self::assertSame(['Revendeurs'], array_column($this->jsonList(), 'name'));
        self::assertSame(2, $this->jsonList()[0]['itemCount']);
        self::assertArrayNotHasKey('items', $this->jsonList()[0], 'the collection answers no rows');

        $this->sendJson('PUT', $this->lists($id), ['version' => $this->storedVersion('price_list', $id), 'name' => 'Revendeurs 2026', 'customerGroupId' => $this->group, 'isActive' => false]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['itemCount'], 'leaving items out keeps the prices');

        $this->sendJson('PUT', $this->lists($id), ['version' => $this->storedVersion('price_list', $id), 'name' => 'Revendeurs 2026', 'items' => [['productId' => $this->nut, 'minQuantity' => '1', 'unitPriceNet' => '280']]]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->json()['customerGroupId'], 'a save writes the whole scope');
        self::assertSame(['ART-002'], array_column($this->arrayAt($this->json(), 'items'), 'productReference'));

        $connection = $this->em()->getConnection();
        $prices = static fn (): array => $connection->fetchAllAssociative('SELECT * FROM price_list_item ORDER BY id');
        $before = [$connection->fetchAllAssociative('SELECT * FROM price_list WHERE id = ?', [$id]), $prices()];
        $this->sendJson('DELETE', $this->lists($id));
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED, 'one way to delete: the records\' own');
        $this->postJson($this->removals(), ['subject' => 'price_list', 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->json();
        self::assertSame(['Revendeurs 2026'], array_column($this->arrayAt($removal, 'items'), 'label'));
        $this->getJson($this->lists());
        self::assertSame([], $this->jsonList());
        self::assertSame([], $prices(), 'the rows go with their list');

        $this->postJson($this->removals('/'.$this->stringAt($removal, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, [$connection->fetchAllAssociative('SELECT * FROM price_list WHERE id = ?', [$id]), $prices()], 'put back within the day with its prices, as it was');
        $actions = $connection->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'price_list' ORDER BY at, action");
        self::assertEqualsCanonicalizing(['price_list.created', 'price_list.revised', 'price_list.revised', 'price_list.deleted', 'price_list.restored'], $actions);
        self::assertEquals(0, $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'price_list' AND changes::text LIKE '%11.5%'"), 'the audit never keeps a price');
    }

    public function testAPriceListNamesTheVersionItWasReadAtAndMovesIt(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->lists(), ['name' => 'Public', 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '12']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version'], 'the answer carries the version read');
        $this->getJson($this->lists());
        self::assertSame(1, $this->jsonList()[0]['version'], 'and so does the list of lists, which the editor opens from');

        $this->sendJson('PUT', $this->lists($id), ['name' => 'Public 2026']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a save without the version it was opened at');
        self::assertContains(['propertyPath' => 'version', 'reason' => 'value_required', 'params' => []], $this->refusals());

        $this->sendJson('PUT', $this->lists($id), ['name' => 'Public 2026', 'version' => 1]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);
        self::assertSame(2, $this->storedVersion('price_list', $id));

        $this->sendJson('PUT', $this->lists($id), ['name' => 'Public 2027', 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a save of the version read before the change is refused');
        self::assertSame('/problems/record-changed', $this->stringAt($this->json(), 'type'));
        $this->getJson($this->lists($id));
        self::assertSame('Public 2026', $this->json()['name'], 'and nothing of it is written');

        $this->sendJson('PUT', $this->lists($id), ['name' => 'Public 2026', 'version' => 2, 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '11']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->storedVersion('price_list', $id), 'a price changed alone moves the version');

        $this->sendJson('PUT', $this->lists($id), ['name' => 'Public 2026', 'version' => 3]);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->storedVersion('price_list', $id), 'a save changing nothing leaves it');
    }

    public function testAPriceChangedOnAnExistingBreakIsUpdatedInPlaceNotInsertedBesideIt(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->lists(), ['name' => 'Public', 'items' => [
            ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '12'],
            ['productId' => $this->screw, 'minQuantity' => '10', 'unitPriceNet' => '11'],
            ['productId' => $this->nut, 'minQuantity' => '1', 'unitPriceNet' => '3'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $ids = fn (): array => $this->em()->getConnection()->fetchAllKeyValue('SELECT product_id || \'@\' || min_quantity, id FROM price_list_item ORDER BY 1');
        $before = $ids();

        // The same break at a new price, then two breaks that swap their prices, one removed and one added.
        $this->sendJson('PUT', $this->lists($id), ['version' => $this->storedVersion('price_list', $id), 'name' => 'Public', 'items' => [
            ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '11'],
            ['productId' => $this->screw, 'minQuantity' => '10', 'unitPriceNet' => '12'],
            ['productId' => $this->screw, 'minQuantity' => '100', 'unitPriceNet' => '9'],
        ]]);

        self::assertResponseIsSuccessful();
        $rows = [];
        foreach ($this->arrayAt($this->json(), 'items') as $row) {
            self::assertIsArray($row);
            $rows[] = [$row['productReference'], $row['minQuantity'], $row['unitPriceNet']];
        }
        sort($rows);
        self::assertSame([['ART-001', '1.000', '11.0000'], ['ART-001', '10.000', '12.0000'], ['ART-001', '100.000', '9.0000']], $rows);
        $after = $ids();
        self::assertCount(3, $after);
        foreach ($after as $key => $rowId) {
            if (isset($before[$key])) {
                self::assertSame($before[$key], $rowId, $key.' keeps its row when only its price moves');
            }
        }
        self::assertArrayNotHasKey($this->nut.'@1.000', $after, 'a break left out of the save is removed');
    }

    public function testAListHoldsAsManyPricesAsTheOperatorLetsAndOneMoreIsRefused(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $most = static::getContainer()->getParameter('app.list_limits')[ListLimits::PRICE_LIST_ITEMS];
        $prices = fn (int $count): array => \array_map(fn (int $from): array => ['productId' => $this->screw, 'minQuantity' => (string) $from, 'unitPriceNet' => '12'], range(1, $count));

        $this->postJson($this->lists(), ['name' => 'Trop longue', 'items' => $prices($most + 1)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'items', 'reason' => 'too_many_entries', 'params' => []]], $this->refusals());

        $this->postJson($this->lists(), ['name' => 'Longue', 'items' => $prices($most)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testARefusedListAnswersConflictOrUnprocessableNamingTheField(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->lists(), ['name' => 'Public']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->lists(), ['name' => 'Public']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'name', 'reason' => 'name_taken', 'params' => []]], $this->refusals(), 'said under the name, as every refused field is');
        $this->postJson($this->lists(), ['name' => 'Revendeurs']);
        $this->sendJson('PUT', $this->lists($this->stringAt($this->json(), 'id')), ['name' => 'Public', 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'name', 'reason' => 'name_taken', 'params' => []]], $this->refusals(), 'said under the name, as every refused field is');

        foreach ([
            'customerId' => [['name' => 'A', 'customerGroupId' => $this->group, 'customerId' => $this->customer], 'customer_or_group', []],
            'validTo' => [['name' => 'B', 'validFrom' => '2026-10-05', 'validTo' => '2026-10-04'], 'last_day_before_first', []],
            'items.0.minQuantity' => [['name' => 'C', 'items' => [['productId' => $this->screw, 'minQuantity' => '0', 'unitPriceNet' => '1']]], 'quantity_above_zero', []],
            'items.0.unitPriceNet' => [['name' => 'D', 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '1.00001']]], 'invalid_price', []],
            'items.1.minQuantity' => [['name' => 'E', 'items' => [['productId' => $this->screw, 'minQuantity' => '5', 'unitPriceNet' => '1'], ['productId' => $this->screw, 'minQuantity' => '5.000', 'unitPriceNet' => '2']]], 'quantity_priced_twice', []],
            'items.0.productId' => [['name' => 'F', 'items' => [['productId' => $this->theirProduct, 'minQuantity' => '1', 'unitPriceNet' => '1']]], 'unknown_choice', []],
            'customerGroupId' => [['name' => 'G', 'customerGroupId' => '0192b7a0-0000-7000-8000-000000000001'], 'unknown_group_id', []],
        ] as $field => [$body, $reason, $params]) {
            $this->postJson($this->lists(), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field, $this->stringAt($this->json(), 'detail'));
            self::assertSame([['propertyPath' => $field, 'reason' => $reason, 'params' => $params]], $this->refusals(), $field);
        }
        // A customer merged away names the one kept, to choose instead.
        $this->em()->getConnection()->executeStatement('UPDATE customer SET merged_into_id = ?, is_active = false WHERE id = ?', [$this->otherCustomer, $this->customer]);
        $this->postJson($this->lists(), ['name' => 'J', 'customerId' => $this->customer]);
        self::assertSame([['propertyPath' => 'customerId', 'reason' => 'customer_merged_choose', 'params' => ['number' => 'CLI-0001', 'kept' => 'CLI-0002']]], $this->refusals());
        $this->postJson($this->lists(), ['name' => 'K', 'customerId' => '0192b7a0-0000-7000-8000-000000000002']);
        self::assertSame([['propertyPath' => 'customerId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());
        $this->postJson($this->lists(), ['name' => ' ']);
        self::assertSame([['propertyPath' => 'name', 'reason' => 'value_required', 'params' => []]], $this->refusals());

        foreach ([['name' => ' '], ['name' => 'H', 'validFrom' => 'tomorrow'], ['name' => 'I', 'customerId' => 'not-a-uuid']] as $body) {
            $this->postJson($this->lists(), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->getJson($this->lists());
        self::assertSame(['Public', 'Revendeurs'], array_column($this->jsonList(), 'name'), 'a refused list leaves nothing behind');
    }

    /** A price is for the product kept: a list made or saved from a page opened before the merge names the one to choose. */
    public function testAListPricesNoProductMergedAway(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->lists(), ['name' => 'Public', 'items' => [['productId' => $this->nut, 'minQuantity' => '1', 'unitPriceNet' => '280']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $list = $this->json();
        $this->em()->getConnection()->executeStatement('UPDATE product SET merged_into_id = ?, is_active = false WHERE id = ?', [$this->nut, $this->screw]);
        $items = [['productId' => $this->nut, 'minQuantity' => '1', 'unitPriceNet' => '280'], ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '1100']];
        $refusal = [['propertyPath' => 'items.1.productId', 'reason' => 'product_merged_choose', 'params' => ['reference' => 'ART-001', 'kept' => 'ART-002']]];

        $this->postJson($this->lists(), ['name' => 'Revendeurs', 'items' => $items]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refusal, $this->refusals());
        $this->sendJson('PUT', $this->lists($this->stringAt($list, 'id')), ['name' => 'Public', 'items' => $items, 'version' => $list['version'] ?? null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refusal, $this->refusals());
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM price_list_item'), 'neither wrote a price');
    }

    public function testAReaderReadsOnlyAndAnotherCompanysListIsNotFound(): void
    {
        $globex = $this->createCompany('Globex 2');
        $this->em()->getConnection()->insert('price_list', ['id' => '0192b7a0-0000-7000-8000-0000000000aa', 'name' => 'Public', 'is_active' => 'true', 'created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-02 09:00:00', 'company_id' => $globex->getId()->toRfc4122()]);
        $this->signedIn(['product.read']);

        $this->getJson($this->lists());
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), "another company's list is not listed");
        $this->postJson($this->lists(), ['name' => 'Public']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->getJson($this->lists('0192b7a0-0000-7000-8000-0000000000aa'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->removals(), ['subject' => 'price_list', 'ids' => ['0192b7a0-0000-7000-8000-0000000000aa']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->em()->getConnection()->insert('price_list', ['id' => '0192b7a0-0000-7000-8000-0000000000ab', 'name' => 'Comptoir', 'is_active' => 'true', 'created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-02 09:00:00', 'company_id' => $this->company->getId()->toRfc4122()]);
        $this->postJson($this->removals(), ['subject' => 'price_list', 'ids' => ['0192b7a0-0000-7000-8000-0000000000ab']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'deleting a list takes writing products');
        self::assertEquals(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM price_list'), 'both lists stay');
        $this->sendJson('PUT', $this->lists('0192b7a0-0000-7000-8000-0000000000aa'), ['name' => 'Mien', 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testNobodySignedInReadsNothing(): void
    {
        $this->getJson($this->lists());
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->getJson($this->price($this->screw));
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheDatabaseRefusesWhatTheDomainRefuses(): void
    {
        $connection = $this->em()->getConnection();
        $company = $this->company->getId()->toRfc4122();
        $base = ['is_active' => 'true', 'created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-02 09:00:00', 'company_id' => $company];
        $connection->insert('price_list', ['id' => '0192b7a0-0000-7000-8000-0000000000b1', 'name' => 'Une'] + $base);

        foreach ([
            [UniqueConstraintViolationException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000b2', 'name' => 'Une'] + $base],
            [DriverException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000b3', 'name' => 'Deux', 'customer_id' => $this->customer, 'customer_group_id' => $this->group] + $base],
            [DriverException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000b4', 'name' => 'Trois', 'valid_from' => '2026-10-05', 'valid_to' => '2026-10-04'] + $base],
        ] as [$expected, $row]) {
            $connection->beginTransaction();
            try {
                $connection->insert('price_list', $row);
                self::fail('The database kept '.$row['name']);
            } catch (\Throwable $refused) {
                $connection->rollBack();
                self::assertInstanceOf($expected, $refused, $row['name']);
                self::assertSame(DriverException::class === $expected, str_contains($refused->getMessage(), 'violates check constraint'), $row['name'].': '.$refused->getMessage());
            }
        }
        $item = ['price_list_id' => '0192b7a0-0000-7000-8000-0000000000b1', 'product_id' => $this->screw, 'company_id' => $company];
        $connection->insert('price_list_item', ['id' => '0192b7a0-0000-7000-8000-0000000000c1', 'min_quantity' => '1', 'unit_price_net' => '1'] + $item);
        foreach ([
            [UniqueConstraintViolationException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000c2', 'min_quantity' => '1', 'unit_price_net' => '2']],
            [DriverException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000c3', 'min_quantity' => '0', 'unit_price_net' => '2']],
            [DriverException::class, ['id' => '0192b7a0-0000-7000-8000-0000000000c4', 'min_quantity' => '2', 'unit_price_net' => '-1']],
        ] as [$expected, $row]) {
            $connection->beginTransaction();
            try {
                $connection->insert('price_list_item', $row + $item);
                self::fail('The database kept a bad row.');
            } catch (\Throwable $refused) {
                $connection->rollBack();
                self::assertInstanceOf($expected, $refused);
                self::assertSame(DriverException::class === $expected, str_contains($refused->getMessage(), 'violates check constraint'));
            }
        }
    }

    public function testThePriceOfAProductFollowsTheCustomerTheQuantityAndTheDay(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->lists(), ['name' => 'Public', 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '1000']]]);
        $this->postJson($this->lists(), ['name' => 'Revendeurs', 'customerGroupId' => $this->group, 'items' => [
            ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '900'],
            ['productId' => $this->screw, 'minQuantity' => '10', 'unitPriceNet' => '800'],
        ]]);
        $this->postJson($this->lists(), ['name' => 'Durand', 'customerId' => $this->customer, 'validFrom' => '2026-11-01', 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '850']]]);
        // Cheaper than everything, and each of them out of play for one reason the database query must know.
        $this->postJson($this->lists(), ['name' => 'Éteinte', 'isActive' => false, 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '1']]]);
        $this->postJson($this->lists(), ['name' => 'Périmée', 'validTo' => '2026-09-30', 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '2']]]);
        $this->postJson($this->lists(), ['name' => 'Pour Amel', 'customerId' => $this->otherCustomer, 'items' => [['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '3']]]);

        $expect = function (string $query, string $price, ?string $list, ?string $minimum): void {
            $this->getJson($this->price($this->screw, $query));
            self::assertResponseIsSuccessful($query);
            self::assertSame([$price, $list, $minimum], [$this->json()['unitPriceNet'], $this->json()['priceListName'], $this->json()['minQuantity']], $query);
        };
        $expect('', '1000.0000', 'Public', '1.000');
        $expect('?customerId='.$this->otherCustomer.'&quantity=50', '3.0000', 'Pour Amel', '1.000');
        $expect('?customerId='.$this->customer.'&on=2026-10-15', '900.0000', 'Revendeurs', '1.000');
        $expect('?customerId='.$this->customer.'&quantity=10&on=2026-10-15', '800.0000', 'Revendeurs', '10.000');
        $expect('?customerId='.$this->customer.'&quantity=9.999&on=2026-10-15', '900.0000', 'Revendeurs', '1.000');
        $expect('?customerId='.$this->customer.'&on=2026-11-01', '850.0000', 'Durand', '1.000');
        // Amel's own list reaches Amel and nobody else: the group's customer (Durand, above) never saw its 3.
        $expect('?customerId='.$this->otherCustomer.'&on=2026-10-15', '3.0000', 'Pour Amel', '1.000');
        // A list's last day is inside it; the day after, and a list switched off, are outside it.
        $expect('?on=2026-09-30', '2.0000', 'Périmée', '1.000');
        $expect('?on=2026-10-01', '1000.0000', 'Public', '1.000');

        $this->getJson($this->price($this->nut, '?customerId='.$this->customer));
        self::assertResponseIsSuccessful();
        self::assertSame(['300.0000', null, null], [$this->json()['unitPriceNet'], $this->json()['priceListName'], $this->json()['minQuantity']], 'a product no list prices keeps its shelf price');
    }

    /**
     * A line sent without a price takes the customer's list price in the use case, not only on the screen (docs/SPEC.md
     * § 7, audit 2026-10-06 A-5): an import, a script or a screen that never asked reaches the API with no price.
     */
    public function testALineSentWithoutAPriceStartsAtTheCustomersListPriceOnAnInvoiceAndADeliveryNote(): void
    {
        $this->signedIn(['product.read', 'product.write', 'invoice.read', 'invoice.write', 'delivery_note.read', 'delivery_note.write']);
        $this->postJson($this->lists(), ['name' => 'Revendeurs', 'customerGroupId' => $this->group, 'items' => [
            ['productId' => $this->screw, 'minQuantity' => '1', 'unitPriceNet' => '900'],
            ['productId' => $this->screw, 'minQuantity' => '10', 'unitPriceNet' => '800'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $lines = [
            ['productId' => $this->screw, 'quantity' => '10'],
            ['productId' => $this->screw, 'quantity' => '2'],
            ['productId' => $this->screw, 'quantity' => '2', 'unitPriceNet' => '950'],
            ['productId' => $this->nut, 'quantity' => '1'],
        ];
        $prices = fn (): array => array_column($this->arrayAt($this->json(), 'lines'), 'unitPriceNet');
        $invoice = fn (array $lines) => $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/invoices', ['customerId' => $this->customer, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null, 'lines' => $lines]);

        $invoice($lines);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['800.0000', '900.0000', '950.0000', '300.0000'], $prices(), 'the break the quantity reaches, a typed price kept, the shelf where no list prices');
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/delivery-notes', ['customerId' => $this->customer, 'lines' => $lines]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['800.0000', '900.0000', '950.0000', '300.0000'], $prices(), 'a delivery note likewise');

        // The client rebooted the kernel, so the company is found again before a row points at it.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(ModuleState::of($company, PriceListsModule::KEY, false, self::heldNow()));
        $this->em()->flush();
        $invoice([['productId' => $this->screw, 'quantity' => '10']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['1250.0000'], $prices(), 'with price lists off, the shelf price');
    }

    public function testTheRepositoryHandsBackOnlyTheListsThatMayPriceThisCustomer(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        foreach ([['Public', null, null], ['Revendeurs', $this->group, null], ['Durand', null, $this->customer], ['Amel', null, $this->otherCustomer]] as [$name, $group, $customer]) {
            $this->postJson($this->lists(), ['name' => $name, 'customerGroupId' => $group, 'customerId' => $customer]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $lists = static::getContainer()->get(PriceListRepository::class);
        $company = $this->company->getId();
        $names = static fn (?string $customer, ?string $group): array => \array_map(
            static fn (PriceList $list): string => $list->getName(),
            $lists->applicable($company, new \DateTimeImmutable('2026-10-15'), null === $customer ? null : Uuid::fromString($customer), null === $group ? null : Uuid::fromString($group)),
        );

        self::assertEqualsCanonicalizing(['Public'], $names(null, null));
        self::assertEqualsCanonicalizing(['Public', 'Amel'], $names($this->otherCustomer, null));
        self::assertEqualsCanonicalizing(['Public', 'Revendeurs', 'Durand'], $names($this->customer, $this->group));
        self::assertEqualsCanonicalizing(['Public', 'Revendeurs'], $names(null, $this->group));
        self::assertSame([], $lists->applicable($this->createCompany('Initech')->getId(), new \DateTimeImmutable('2026-10-15'), null, null), "another company's lists never apply");
    }

    public function testAnUnreadableQuestionAboutAPriceIsRefused(): void
    {
        $this->signedIn(['product.read']);

        // Of the quantities only zero passes the route's own pattern: the rest are refused by it, on their parameter, with the same words.
        $refusedAs = ['?quantity=0' => ['quantity', 'invalid_quantity'], '?quantity=-1' => ['quantity', 'invalid_quantity'], '?quantity=1.2345' => ['quantity', 'invalid_quantity'], '?quantity=abc' => ['quantity', 'invalid_quantity'], '?on=tomorrow' => ['on', 'not_a_date'], '?on=2026-13-45' => ['on', 'not_a_date'], '?customerId=not-a-uuid' => ['customerId', 'invalid_value']];
        foreach ($refusedAs as $query => [$field, $reason]) {
            $this->getJson($this->price($this->screw, $query));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $query);
            self::assertSame([$reason, []], $this->refusalOf($field), $query);
        }
        $this->getJson($this->price($this->theirProduct));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->price('0192b7a0-0000-7000-8000-000000000001'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function lists(?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/price-lists'.(null === $id ? '' : '/'.$id);
    }

    private function removals(string $rest = ''): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/record-removals'.$rest;
    }

    private function price(string $productId, string $query = ''): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/products/'.$productId.'/price'.$query;
    }
}
