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
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class PurchaseOrdersTest extends ApiTestCase
{
    private const string ABSENT = '0192c3a4-0000-7000-8000-000000000000';
    private const string PASSWORD = 'password-1234';
    private const array WRITER = ['company.read', 'purchase.read', 'purchase.write', 'purchase.remove'];
    private const array RECEIVER = ['company.read', 'purchase.read', 'purchase.receive'];
    private const array BUYER = ['company.read', 'purchase.read', 'purchase.write', 'purchase.remove', 'purchase.receive', 'product.cost.read'];

    private Company $company;
    private string $vendor;
    private string $screws;
    private string $paint;
    private string $fitting;
    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme', named: false);
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $screws = Product::create($this->company, 'VIS-6', new ProductDetails('Vis 6 mm', null, ProductKind::Goods, '0.500'), $piece, null, [], $now);
        $screws->reviseCost('0.250', $now);
        $paint = Product::create($this->company, 'PEINT-1', new ProductDetails('Peinture blanche', null, ProductKind::Goods, '30'), $piece, null, [], $now);
        $paint->track(ProductTracking::Lot, $now);
        $fitting = Product::create($this->company, 'POSE', new ProductDetails('Pose', null, ProductKind::Service, '40'), $piece, null, [], $now);
        $vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Quincaillerie du Sud'), $now);
        foreach ([$screws, $paint, $fitting, $vendor] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        [$this->screws, $this->paint, $this->fitting] = \array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), [$screws, $paint, $fitting]);
        $this->vendor = $vendor->getId()->toRfc4122();

        $this->createUser('owner@twes.local', self::PASSWORD, $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', self::PASSWORD);
        $this->getJson($this->companyPath().'/stock-locations');
        self::assertResponseIsSuccessful();
        $this->site = $this->stringAt($this->jsonList()[0], 'id');
    }

    /**
     * A sent order whose goods are not all in is late once the day they were expected and the days of grace the
     * company gives have passed on the company's own day; a draft, an order naming no day or a closed one never is.
     */
    public function testASentOrderIsLateOnceItsExpectedDayAndTheCompanysGraceHavePassed(): void
    {
        $this->signedIn('writer', self::WRITER);
        $order = function (?string $expectedOn, bool $send = true): string {
            $this->postJson($this->path(), ['vendorId' => $this->vendor, 'expectedOn' => $expectedOn, 'lines' => [['productId' => $this->screws, 'quantity' => '10']]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $id = $this->stringAt($this->json(), 'id');
            if ($send) {
                $this->postJson($this->path($id).'/send', null);
                self::assertResponseIsSuccessful();
            }

            return $id;
        };
        $yesterday = $order(self::dayOf($this->company, '-1 day'));
        $today = $order($this->today());
        $undated = $order(null);
        $draft = $order(self::dayOf($this->company, '-5 days'), false);
        $late = function (): array {
            $this->getJson($this->path());
            self::assertResponseIsSuccessful();

            return array_column($this->jsonList(), 'late', 'id');
        };

        $shown = $late();
        self::assertSame([true, false, false, false], [$shown[$yesterday] ?? null, $shown[$today] ?? null, $shown[$undated] ?? null, $shown[$draft] ?? null], 'expected yesterday is late; today is not yet; no day, no lateness; a draft is not sent');

        // The list's « En retard » finds the rows showing it, alone or beside a status, and its chip counts them.
        $asked = function (string $query): array {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            $ids = array_column($this->jsonList(), 'id');
            sort($ids);

            return $ids;
        };
        $counted = function (): mixed {
            $this->getJson($this->companyPath().'/purchase-order-status-counts');
            self::assertResponseIsSuccessful();

            return $this->arrayAt($this->json(), 'statuses')['late'] ?? null;
        };
        $both = [$yesterday, $draft];
        sort($both);
        self::assertSame([[$yesterday], $both, 1], [$asked('status[]=late'), $asked('status[]=late&status[]=draft'), $counted()]);
        $this->getJson($this->path($yesterday));
        self::assertTrue($this->json()['late'], 'its page says the same');

        $this->give('purchase_order.late_grace_days', 1);
        self::assertFalse($late()[$yesterday], 'one day of grace: expected yesterday is not late yet');
        self::assertSame([[], 0], [$asked('status[]=late'), $counted()], 'the filter counts the same grace');

        $this->give('purchase_order.late_grace_days', 0);
        $this->postJson($this->path($yesterday).'/cancel', null);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['late'], 'cancelled, nothing is awaited');
        self::assertSame([[], 0], [$asked('status[]=late'), $counted()]);
    }

    public function testAWriterDraftsAnOrderWhoseLinesStartFromTheirProductsAndSeesNoPrice(): void
    {
        $this->signedIn('writer', self::WRITER);

        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'expectedOn' => '2026-11-02', 'lines' => [
            ['productId' => $this->screws, 'quantity' => '500', 'unitPriceNet' => '9'],
        ]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $order = $this->json();
        self::assertSame(['draft', null, null, null], [$order['status'], $order['number'], $order['issueDate'], $order['vendorSnapshot']]);
        self::assertSame([$this->vendor, 'Quincaillerie du Sud', '2026-11-02'], [$order['vendorId'], $order['vendorName'], $order['expectedOn']]);
        $line = $this->arrayAt($order, 'lines')[0];
        self::assertIsArray($line);
        self::assertSame(['VIS-6', 'Vis 6 mm', '500.000', 'none'], [$line['productReference'], $line['description'], $line['quantity'], $line['productTracking']]);
        self::assertSame(['0.000', '500.000'], [$line['received'], $line['outstanding']]);
        // A price is a cost: one sent by whoever may not read costs is not kept, and none is told back.
        self::assertSame([null, null, null], [$line['unitPriceNet'], $line['net'], $order['totalNet']]);
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT unit_price_net FROM purchase_order_line'));
        self::assertSame('[]', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'purchase_order.created'"));

        // An order a cost reader priced is read without its prices, in the list as on its own.
        $this->signedIn('buyer', self::BUYER);
        $priced = $this->draft();
        $this->signedIn('writer', self::WRITER);
        foreach ([$this->path($priced), $this->path().'?q=sud'] as $read) {
            $this->getJson($read);
            self::assertResponseIsSuccessful();
            foreach (str_contains($read, '?') ? $this->jsonList() : [$this->json()] as $row) {
                self::assertNull($row['totalNet'], $read);
                self::assertSame([], array_filter(array_column($this->rows($row, 'lines'), 'unitPriceNet'), static fn (mixed $price): bool => null !== $price), $read);
            }
        }
    }

    public function testACostReaderSeesTheProductsCostAsTheLinesPriceAndTheNetAmounts(): void
    {
        $this->signedIn('buyer', self::BUYER);

        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => [
            ['productId' => $this->screws, 'quantity' => '500'],
            ['productId' => $this->screws, 'quantity' => '3', 'unitPriceNet' => '0.3333'],
        ]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $order = $this->json();
        $lines = $this->arrayAt($order, 'lines');
        self::assertSame(['0.2500', '0.3333'], array_column($lines, 'unitPriceNet'));
        self::assertSame(['125.000', '1.000'], array_column($lines, 'net'));
        self::assertSame('126.000', $order['totalNet']);
        // What the screen writes a price at, as the printed order does: the dinar's three decimals, more only when a
        // price has them.
        self::assertSame(3, $order['currencyScale']);
    }

    /**
     * Whoever may not read costs saves an order without its prices: each line keeps its own, whichever others name the
     * same product, are taken off or are added. They see no price, so nothing would tell them of one changed.
     */
    public function testEachLineOfOneProductKeepsItsOwnPriceWhenSavedWithoutTheRightToReadCosts(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => [
            ['productId' => $this->screws, 'quantity' => '500', 'unitPriceNet' => '0.2500'],
            ['productId' => $this->screws, 'quantity' => '3', 'unitPriceNet' => '0.3333'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->signedIn('writer', self::WRITER);
        $prices = fn (): array => $this->em()->getConnection()->fetchFirstColumn('SELECT unit_price_net FROM purchase_order_line WHERE purchase_order_id = ? ORDER BY position', [$id]);
        $save = function (array $lines, string $expectedOn) use ($id): void {
            $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $this->storedVersion('purchase_order', $id), 'expectedOn' => $expectedOn, 'lines' => $lines]);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        };

        // Without the lines' ids, as a program may send them: taken in their order.
        $save([['productId' => $this->screws, 'quantity' => '500'], ['productId' => $this->screws, 'quantity' => '4']], '2026-11-02');
        self::assertSame(['0.2500', '0.3333'], $prices(), 'each line of the product keeps its own');

        // The first is taken off, and one more of the product is asked for before the line that stays.
        $save([['id' => $this->lineIds($id)[1], 'productId' => $this->screws, 'quantity' => '4']], '2026-11-03');
        self::assertSame(['0.3333'], $prices(), 'the line that stays is not given the price of the one taken off');
        $save([['productId' => $this->screws, 'quantity' => '20'], ['id' => $this->lineIds($id)[0], 'productId' => $this->screws, 'quantity' => '4']], '2026-11-04');
        self::assertSame([null, '0.3333'], $prices(), 'a line added has no price until someone who reads costs gives it');

        // A line now ordering another product leaves its price behind.
        $save([['id' => $this->lineIds($id)[1], 'productId' => $this->paint, 'quantity' => '4']], '2026-11-05');
        self::assertSame([null], $prices());
        foreach (['first', ''] as $written) {
            $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $this->storedVersion('purchase_order', $id), 'lines' => [['id' => $written, 'productId' => $this->paint, 'quantity' => '4']]]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, "an id is one, « $written » is none");
        }
    }

    public function testWhatTheOrderRefusesAnswersUnprocessableNamingTheField(): void
    {
        $this->signedIn('writer', self::WRITER);
        $screws = ['productId' => $this->screws, 'quantity' => '1'];

        foreach ([
            ['vendorId', ['vendorId' => self::ABSENT, 'lines' => [$screws]], 'unknown_choice', []],
            ['establishmentId', ['vendorId' => $this->vendor, 'establishmentId' => self::ABSENT, 'lines' => [$screws]], 'unknown_choice', []],
            ['lines[0].quantity', ['vendorId' => $this->vendor, 'lines' => [[...$screws, 'quantity' => '1.5']]], 'quantity_decimals', ['unit' => 'C62', 'decimals' => 0]],
            ['lines[0].quantity', ['vendorId' => $this->vendor, 'lines' => [[...$screws, 'quantity' => '0']]], 'quantity_above_zero', []],
            ['lines[1].productId', ['vendorId' => $this->vendor, 'lines' => [$screws, ['productId' => self::ABSENT, 'quantity' => '1']]], 'unknown_choice', []],
            ['lines[0].productId', ['vendorId' => $this->vendor, 'lines' => [['productId' => $this->fitting, 'quantity' => '1']]], 'not_stocked', []],
        ] as [$field, $body, $reason, $params]) {
            $this->postJson($this->path(), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringStartsWith($field.': ', $this->stringAt($this->json(), 'detail'), $field);
            self::assertSame([$reason, $params], $this->refusalOf($field), $field.': the refusal names its field and why, which the screen says');
        }
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM purchase_order'));
    }

    public function testSendingNumbersTheOrderKeepsTheVendorAsItWasAndFixesIt(): void
    {
        $this->signedIn('writer', self::WRITER);
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $empty = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($empty).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith('lines: ', $this->stringAt($this->json(), 'detail'));

        $id = $this->draft();
        $this->getJson($this->path($id));
        $version = $this->intAt($this->json(), 'version');
        $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $version, 'remarksPrinted' => 'Livrer le matin', 'lines' => [['productId' => $this->screws, 'quantity' => '12']]]);
        self::assertResponseIsSuccessful();
        self::assertSame('12.000', $this->rows($this->json(), 'lines')[0]['quantity'] ?? null);
        self::assertSame(['fields' => ['remarksPrinted', 'lines']], json_decode($this->text("SELECT changes::text FROM audit_log WHERE action = 'purchase_order.revised'"), true));
        $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $version, 'lines' => [['productId' => $this->screws, 'quantity' => '13']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a revision opened before the last one is refused');

        $this->postJson($this->path($id).'/send', null);

        self::assertResponseIsSuccessful();
        $order = $this->json();
        self::assertSame('sent', $order['status']);
        self::assertMatchesRegularExpression('/^BCF-\d{4}-\d{2}-00001$/', $this->stringAt($order, 'number'));
        self::assertNotNull($order['issueDate']);
        self::assertSame(['FRN-0001', 'Quincaillerie du Sud'], [$this->section($order, 'vendorSnapshot')['number'], $this->section($order, 'vendorSnapshot')['name']]);
        $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $this->intAt($order, 'version'), 'lines' => [['productId' => $this->screws, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a sent order is the vendor\'s now');
        self::assertSame(['order_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        // Sent again as the screen held it before its answer was lost: the state it stands in is said, never a save since.
        $this->sendJson('PUT', $this->path($id), ['vendorId' => $this->vendor, 'version' => $this->intAt($order, 'version') - 1, 'lines' => [['productId' => $this->screws, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a resend with the version the screen held');
        self::assertSame(['order_no_longer_draft', ['reference']], $this->refusedWholeAs(), 'said as its state, not as a save since');
        $this->postJson($this->path($id).'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['order_sent_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
    }

    /**
     * The question before sending names the number the draft will carry, as an invoice's does before issuing, and
     * asking takes nothing from the series; a sent order has none left to be told, and another company's is no one's.
     */
    public function testADraftOrderIsToldTheNumberSendingWillGiveItAndAskingTakesNone(): void
    {
        $this->signedIn('writer', self::WRITER);
        $first = $this->draft();
        $second = $this->draft();

        $this->getJson($this->path($first).'/next-number');
        self::assertResponseIsSuccessful();
        $told = $this->stringAt($this->json(), 'number');
        $this->getJson($this->path($second).'/next-number');
        self::assertSame($told, $this->stringAt($this->json(), 'number'), 'asking took nothing from the series');
        $this->postJson($this->path($first).'/send', null);
        self::assertResponseIsSuccessful();
        self::assertSame($told, $this->stringAt($this->json(), 'number'), 'the number said is the number given');

        $this->getJson($this->path($first).'/next-number');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['order_sent_already', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        $this->getJson($this->path($second).'/next-number');
        self::assertNotSame($told, $this->stringAt($this->json(), 'number'), 'the next draft is told the next number');
        $this->getJson('/api/companies/'.$this->createCompany('Elsewhere')->getId()->toRfc4122().'/purchase-orders/'.$second.'/next-number');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testACompanyMayRefuseToSendAnOrderToAVendorDeactivatedSinceItsDraft(): void
    {
        $this->signedIn('writer', self::WRITER);
        $draft = $this->draft();
        $before = $this->draft();
        $vendor = $this->em()->find(Vendor::class, Uuid::fromString($this->vendor)) ?? throw new \LogicException('no vendor');
        $vendor->revise($vendor->getNumber(), $vendor->getProfile(), false, self::heldNow());
        $this->em()->flush();
        // By default a draft keeps the vendor it was written for, as it did before the company could choose.
        $this->postJson($this->path($before).'/send', null);
        self::assertResponseIsSuccessful();
        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'refused');

        $this->postJson($this->path($draft).'/send', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['vendor_deactivated', ['number' => 'FRN-0001']], $this->refusalOf('vendorId'), 'the screen says which vendor and why');
        self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM purchase_order WHERE id = ?', [$draft]), 'refused before the series');

        $this->companyChooses($this->company, 'document.inactive_party_at_issue', 'allowed');
        $this->postJson($this->path($draft).'/send', null);
        self::assertResponseIsSuccessful();
    }

    public function testGoodsReceivedInPartsGoOnTheShelvesNamingTheirReceiptAndFinishTheOrder(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.2000']]);
        $line = $this->lineIds($id)[0];

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'supplierReference' => 'BL-778', 'lines' => [
            ['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '4'],
        ]]);

        self::assertResponseIsSuccessful();
        $order = $this->json();
        self::assertSame('partly_received', $order['status']);
        self::assertSame(['4.000', '6.000'], [$this->rows($order, 'lines')[0]['received'] ?? null, $this->rows($order, 'lines')[0]['outstanding'] ?? null]);
        $receipts = $this->rows($order, 'receipts');
        self::assertCount(1, $receipts);
        self::assertSame(['BL-778', $this->today()], [$receipts[0]['supplierReference'] ?? null, $receipts[0]['receivedOn'] ?? null]);

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '6', 'unitCost' => '0.2600'],
        ]]);

        self::assertResponseIsSuccessful();
        self::assertSame('received', $this->json()['status']);
        $movements = $this->em()->getConnection()->fetchAllAssociative(
            'SELECT m.quantity, m.source_type, m.unit_cost, m.supplier_reference, m.vendor_id::text AS vendor, l.id::text AS receipt_line FROM stock_movement m LEFT JOIN goods_receipt_line l ON l.id = m.source_id ORDER BY m.at, m.quantity',
        );
        self::assertSame([
            ['quantity' => '4.000', 'source_type' => 'receipt', 'unit_cost' => '0.2000', 'supplier_reference' => 'BL-778', 'vendor' => $this->vendor],
            ['quantity' => '6.000', 'source_type' => 'receipt', 'unit_cost' => '0.2600', 'supplier_reference' => null, 'vendor' => $this->vendor],
        ], \array_map(static fn (array $row): array => array_diff_key($row, ['receipt_line' => true]), $movements));
        self::assertNotContains(null, array_column($movements, 'receipt_line'), 'each movement names the receipt line it came from');
        self::assertSame(['purchase_order.received', 'purchase_order.received'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE action = 'purchase_order.received'"));

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a received order takes no more goods');
        self::assertSame(['order_not_open', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
    }

    /**
     * No unit converts into another: goods ordered in one and counted in another since move nothing, neither stock nor
     * cost, and whoever receives them hears it, while the order records that they came and the other lines go in.
     */
    public function testGoodsOrderedInAUnitTheProductIsNoLongerCountedInMoveNoStockAndSaySo(): void
    {
        $this->give('stock.cost_on_receive', 'last');
        $this->em()->getConnection()->executeStatement("UPDATE product SET tracking = 'none' WHERE id = ?", [$this->paint]);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '5'], ['productId' => $this->paint, 'quantity' => '4', 'unitPriceNet' => '20']]);
        $kilogram = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('KGM', $this->company->getId());
        self::assertNotNull($kilogram);
        $this->em()->getConnection()->executeStatement('UPDATE product SET unit_id = ? WHERE id = ?', [$kilogram->getId(), $this->screws]);
        [$first, $second] = $this->lineIds($id);

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $first, 'locationId' => $this->site, 'quantity' => '10'],
            ['orderLineId' => $second, 'locationId' => $this->site, 'quantity' => '4'],
        ]]);

        self::assertResponseIsSuccessful();
        $said = $this->effects('stock.document_not_moved');
        $order = $this->json();
        self::assertSame(['received', '10.000'], [$order['status'], $this->rows($order, 'lines')[0]['received'] ?? null], 'the order records that they came');
        self::assertSame([['product' => $this->paint, 'quantity' => '4.000']], $this->em()->getConnection()->fetchAllAssociative('SELECT product_id::text AS product, quantity FROM stock_movement'));
        self::assertSame(['0.2500', '20.0000'], $this->em()->getConnection()->fetchFirstColumn('SELECT cost_price FROM product WHERE id IN (?, ?) ORDER BY cost_price', [$this->screws, $this->paint]));
        self::assertSame([['kind' => 'stock.document_not_moved', 'id' => $id, 'params' => ['document' => 'purchase_order', 'outcome' => 'left_out', 'number' => $order['number']]]], $said);
    }

    /** A sent order keeps naming what the vendor was sent; merged away since, its goods come in as the product kept. */
    public function testGoodsOrderedOfAProductMergedSinceComeInAsTheProductKept(): void
    {
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $doubled = Product::create($company, 'VIS-6B', new ProductDetails('Vis 6 mm', null, ProductKind::Goods, '0.5'), $piece, null, [], self::heldNow());
        $this->em()->persist($doubled);
        $this->em()->flush();
        $id = $this->sent([['productId' => $doubled->getId()->toRfc4122(), 'quantity' => '10', 'unitPriceNet' => '0.30'], ['productId' => $this->screws, 'quantity' => '4', 'unitPriceNet' => '0.20']]);
        $this->give('stock.cost_on_receive', 'last');
        [$first, $second] = $this->lineIds($id);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->companyPath().'/record-merges', ['subject' => 'product', 'keptId' => $this->screws, 'ids' => [$doubled->getId()->toRfc4122()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $first, 'locationId' => $this->site, 'quantity' => '10'],
            ['orderLineId' => $second, 'locationId' => $this->site, 'quantity' => '4'],
        ]]);

        self::assertResponseIsSuccessful();
        self::assertSame([['product' => $this->screws, 'quantity' => '14.000']], $this->em()->getConnection()->fetchAllAssociative("SELECT product_id::text AS product, SUM(quantity)::text AS quantity FROM stock_movement WHERE source_type = 'receipt' GROUP BY product_id"));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*)::int FROM product_cost_change WHERE source <> 'edited'"), 'one delivery moves the product\'s cost once');
        $this->getJson($this->companyPath().'/stock-options/on-hand?ids[]='.$doubled->getId()->toRfc4122());
        self::assertSame(['14.000'], array_column($this->rows($this->json(), 'items'), 'onHand'), 'a document still naming the product merged away reads what the kept one holds');
    }

    public function testAReceiptBringsNoMoreThanIsExpectedAndARefusedOneMovesNothing(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10'], ['productId' => $this->paint, 'quantity' => '2']]);
        [$screws, $paint] = $this->lineIds($id);

        foreach ([
            ['lines', [], 'lines_required'],
            ['lines[1].quantity', [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '4'], ['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '7']], 'above_expected'],
            ['lines[0].orderLineId', [['orderLineId' => self::ABSENT, 'locationId' => $this->site, 'quantity' => '1']], 'unknown_choice'],
            ['lines[0].locationId', [['orderLineId' => $screws, 'locationId' => self::ABSENT, 'quantity' => '1']], 'unknown_choice'],
            ['lines[1].lotCode', [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '1'], ['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '1']], 'lot_required'],
            ['lines[0].lotExpiresOn', [['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '1', 'lotExpiresOn' => '2027-01-01']], 'expiry_needs_lot'],
        ] as [$field, $lines, $reason]) {
            $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => $lines]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringStartsWith($field.': ', $this->stringAt($this->json(), 'detail'), $field);
            self::assertSame($reason, $this->refusalOf($field)[0], "$field: said in the reader's words");
        }
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '11']]]);
        self::assertSame('above_expected', $this->refusalOf('lines[0].quantity')[0], 'what is still expected');
        $params = $this->refusalOf('lines[0].quantity')[1];
        self::assertIsArray($params);
        self::assertSame('10', $params['quantity'] ?? null, 'in the decimals its unit counts in');
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => '2099-01-01', 'lines' => [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'goods do not arrive tomorrow');
        self::assertSame(['after_today', []], $this->refusalOf('receivedOn'));

        $connection = $this->em()->getConnection();
        self::assertEquals([0, 0], [$connection->fetchOne('SELECT count(*) FROM stock_movement'), $connection->fetchOne('SELECT count(*) FROM goods_receipt')]);
        self::assertSame(['0.000', '0.000'], $connection->fetchFirstColumn('SELECT received FROM purchase_order_line ORDER BY position'));

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '2', 'lotCode' => 'L-2611', 'lotExpiresOn' => '2028-06-30']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['L-2611', '2028-06-30'], array_values($connection->fetchAssociative('SELECT l.code, l.expires_on::text FROM stock_movement m JOIN stock_lot l ON l.id = m.lot_id') ?: []));
    }

    /**
     * A vendor often delivers a little more than ordered: a company may accept up to a share above each line's ordered
     * quantity (`purchase_receipt.over_receipt_tolerance_percent`, 0 by default, which refuses anything above, as before). Each
     * line says what may still be received, counted in its unit's decimals; above it, the refusal names the share.
     */
    public function testAReceiptMayBringUpToTheCompanysToleranceAboveWhatWasOrdered(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        [$screws] = $this->lineIds($id);
        $this->getJson($this->path($id));
        self::assertSame(['0.000', '10.000'], [$this->rows($this->json(), 'lines')[0]['received'] ?? null, $this->rows($this->json(), 'lines')[0]['receivable'] ?? null], 'no tolerance: what is outstanding');

        $this->give('purchase_receipt.over_receipt_tolerance_percent', 15);
        $this->getJson($this->path($id));
        self::assertSame('11.000', $this->rows($this->json(), 'lines')[0]['receivable'] ?? null, '15 % of 10 pieces is 1.5, and a piece is whole');

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '12']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['above_tolerance', ['quantity' => '11', 'reference' => 'VIS-6', 'percent' => 15]], $this->refusalOf('lines[0].quantity'));

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '11']]]);
        self::assertResponseIsSuccessful();
        $order = $this->json();
        self::assertSame('received', $order['status']);
        self::assertSame(['11.000', '0.000', '0.000'], [$this->rows($order, 'lines')[0]['received'] ?? null, $this->rows($order, 'lines')[0]['outstanding'] ?? null, $this->rows($order, 'lines')[0]['receivable'] ?? null]);
    }

    /**
     * Goods recorded by mistake: the receipt cancelled takes them off the shelves, line by line, and the order waits
     * for them again. Nothing is erased: the receipt stays, saying when, and each movement is answered by its own.
     */
    public function testAReceiptRecordedByMistakeIsCancelledItsGoodsTakenOffTheShelvesAndExpectedAgain(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.2000'], ['productId' => $this->paint, 'quantity' => '2', 'unitPriceNet' => '20']]);
        [$screws, $paint] = $this->lineIds($id);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '4'],
            ['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '6'],
            ['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '2', 'lotCode' => 'L-1'],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertSame('received', $this->json()['status']);
        $receipt = $this->stringAt($this->rows($this->json(), 'receipts')[0] ?? [], 'id');
        self::assertNull($this->rows($this->json(), 'receipts')[0]['cancelledAt'] ?? null);
        $this->signedIn('clerk', self::RECEIVER);

        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);

        self::assertResponseIsSuccessful();
        $order = $this->json();
        self::assertSame('sent', $order['status']);
        self::assertSame([['0.000', '10.000'], ['0.000', '2.000']], \array_map(static fn (array $line): array => [$line['received'] ?? null, $line['outstanding'] ?? null], $this->rows($order, 'lines')));
        self::assertIsString($this->rows($order, 'receipts')[0]['cancelledAt'] ?? null, 'the receipt stays, saying when it was cancelled');
        $connection = $this->em()->getConnection();
        self::assertSame(['0.000', '0.000'], $connection->fetchFirstColumn('SELECT SUM(quantity) FROM stock_movement GROUP BY product_id'));
        self::assertEquals(3, $connection->fetchOne("SELECT count(*) FROM stock_movement r JOIN stock_movement m ON m.id = r.reverses_movement_id WHERE r.source_type = 'reversal' AND r.quantity = -m.quantity"), 'each movement answered by its own');
        self::assertSame(['["status", "receiptId"]'], $connection->fetchFirstColumn("SELECT jsonb_path_query_array(changes::jsonb, '$.keyvalue().key')::text FROM audit_log WHERE action = 'purchase_order.receipt_cancelled'"));

        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'cancelled once');
        self::assertSame(['receipt_cancelled_already', ['reference']], $this->refusedWholeAs());

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '10']]]);
        self::assertResponseIsSuccessful();
        self::assertSame('partly_received', $this->json()['status'], 'the right receipt goes in');
    }

    /** What reached the shelves and left them since cannot be taken off them: the whole receipt stays, naming the goods and the place. */
    public function testAReceiptWhoseGoodsWereCountedOrLeftSinceStaysWholeNamingThem(): void
    {
        $this->signedIn('owner', []);
        $id = $this->sent([['productId' => $this->paint, 'quantity' => '2', 'unitPriceNet' => '20'], ['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.2000']]);
        [$paint, $screws] = $this->lineIds($id);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '2', 'lotCode' => 'L-1'],
            ['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '10'],
        ]]);
        self::assertResponseIsSuccessful();
        $receipt = $this->stringAt($this->rows($this->json(), 'receipts')[0] ?? [], 'id');
        $this->postJson($this->companyPath().'/stock-movements', ['operation' => 'loss', 'productId' => $this->screws, 'locationId' => $this->site, 'quantity' => '1', 'reason' => 'stolen']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $movements = $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_movement');

        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['receipt_goods_gone', ['reference', 'place']], $this->refusedWholeAs());
        self::assertStringContainsString('VIS-6', (string) $this->client->getResponse()->getContent());
        self::assertSame($movements, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_movement'), 'the paint taken off first is back: all or nothing');
        self::assertSame('received', $this->em()->getConnection()->fetchOne('SELECT status FROM purchase_order WHERE id = ?', [$id]));

        $this->postJson($this->companyPath().'/stock-movements', ['operation' => 'count', 'productId' => $this->screws, 'locationId' => $this->site, 'quantity' => '12']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['receipt_counted_since', ['reference', 'place']], $this->refusedWholeAs());
    }

    /** The product's cost the receipt had moved stays, and whoever reads costs hears the figure once per product. */
    public function testCancellingAReceiptSaysTheCostItLeft(): void
    {
        $this->give('stock.cost_on_receive', 'last');
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.4000']]);
        [$line] = $this->lineIds($id);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [
            ['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '4'],
            ['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '6'],
        ]]);
        self::assertResponseIsSuccessful();
        $receipt = $this->stringAt($this->rows($this->json(), 'receipts')[0] ?? [], 'id');

        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);

        self::assertResponseIsSuccessful();
        self::assertSame([['kind' => 'stock.reversed_cost_kept', 'id' => $this->screws, 'params' => ['cost' => '0.4000']]], $this->effects());
        self::assertSame('0.4000', $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE id = ?', [$this->screws]));
    }

    public function testAReceiptIsCancelledByWhoeverReceivesOnItsOwnOrderAlone(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        [$line] = $this->lineIds($id);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '4']]]);
        $receipt = $this->stringAt($this->rows($this->json(), 'receipts')[0] ?? [], 'id');
        $other = $this->sent([['productId' => $this->screws, 'quantity' => '1']]);

        $this->postJson($this->path($other)."/receipts/$receipt/cancel", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->signedIn('writer', self::WRITER);
        $this->postJson($this->path($id)."/receipts/$receipt/cancel", null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'whoever writes orders without receiving is answered as a stranger');
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM goods_receipt WHERE cancelled_at IS NULL'));
    }

    public function testWhoeverMayNotReadCostsReceivesAtTheOrdersPriceAndLeavesTheRestToComplete(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.2000'], ['productId' => $this->paint, 'quantity' => '1']]);
        [$screws, $paint] = $this->lineIds($id);
        $this->em()->getConnection()->executeStatement('UPDATE purchase_order_line SET unit_price_net = NULL WHERE id = ?', [$paint]);
        $this->signedIn('clerk', self::RECEIVER);

        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'apply' => 'last', 'lines' => [
            ['orderLineId' => $screws, 'locationId' => $this->site, 'quantity' => '10', 'unitCost' => '9'],
            ['orderLineId' => $paint, 'locationId' => $this->site, 'quantity' => '1', 'lotCode' => 'L-1'],
        ]]);

        self::assertResponseIsSuccessful();
        $order = $this->json();
        self::assertSame([null, null], array_column($this->arrayAt($order, 'lines'), 'unitPriceNet'));
        self::assertSame([null, null], array_column($this->rows($this->rows($order, 'receipts')[0] ?? [], 'lines'), 'unitCost'));
        self::assertSame(
            [['unit_cost' => '0.2000', 'cost_to_complete' => false], ['unit_cost' => null, 'cost_to_complete' => true]],
            $this->em()->getConnection()->fetchAllAssociative('SELECT unit_cost, cost_to_complete FROM stock_movement ORDER BY quantity DESC'),
        );
        self::assertSame('0.2500', $this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE id = ?', [$this->screws]), 'whoever may not read costs moves no cost');
    }

    public function testALineKeepsTheVendorsOwnCodeForItsProductAndOnlyACostReaderReadsIt(): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $other = Vendor::create($company, 'FRN-0002', new VendorProfile('Outillage du Nord'), self::heldNow());
        $this->em()->persist($other);
        $this->codes([
            new BarcodeLine(BarcodeRole::Unit, new Barcode('6191234567897'), 1),
            // A carton's code is not the code of what a line counts.
            new BarcodeLine(BarcodeRole::Supplier, new Barcode('SUD-C100'), 100, $this->vendorEntity($this->vendor)),
            new BarcodeLine(BarcodeRole::Supplier, new Barcode('SUD-VIS6'), 1, $this->vendorEntity($this->vendor)),
            new BarcodeLine(BarcodeRole::Supplier, new Barcode('NORD-61'), 1, $other),
        ]);
        $otherId = $other->getId()->toRfc4122();

        $this->signedIn('buyer', self::BUYER);
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => [
            ['productId' => $this->screws, 'quantity' => '10'],
            ['productId' => $this->paint, 'quantity' => '2'],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame(['SUD-VIS6', null], array_column($this->rows($this->json(), 'lines'), 'vendorCode'));

        // Another vendor named by the next save brings its own code, and the lines did not change for it.
        $this->sendJson('PUT', $this->path($id), ['vendorId' => $otherId, 'version' => $this->intAt($this->json(), 'version'), 'lines' => [
            ['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.2500'],
            ['productId' => $this->paint, 'quantity' => '2'],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['NORD-61', null], array_column($this->rows($this->json(), 'lines'), 'vendorCode'));
        self::assertSame(['fields' => ['vendorId']], json_decode($this->text("SELECT changes::text FROM audit_log WHERE action = 'purchase_order.revised'"), true));

        // What the vendor's code is when the order goes out is what the order keeps.
        $this->codes([new BarcodeLine(BarcodeRole::Supplier, new Barcode('NORD-62'), 1, $this->vendorEntity($otherId))]);
        $this->postJson($this->path($id).'/send', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['NORD-62', null], array_column($this->rows($this->json(), 'lines'), 'vendorCode'));
        $this->codes([new BarcodeLine(BarcodeRole::Supplier, new Barcode('NORD-63'), 1, $this->vendorEntity($otherId))]);
        $this->getJson($this->path($id));
        self::assertSame(['NORD-62', null], array_column($this->rows($this->json(), 'lines'), 'vendorCode'));

        // A supplier's code is a cost reader's to read, in the order as on the product.
        $this->signedIn('writer', self::WRITER);
        foreach ([$this->path($id), $this->path().'?q=nord'] as $read) {
            $this->getJson($read);
            self::assertResponseIsSuccessful();
            foreach (str_contains($read, '?') ? $this->jsonList() : [$this->json()] as $row) {
                self::assertSame([null, null], array_column($this->rows($row, 'lines'), 'vendorCode'), $read);
            }
        }
        self::assertSame('NORD-62', $this->text('SELECT vendor_code FROM purchase_order_line WHERE vendor_code IS NOT NULL'));
    }

    public function testAnOrderIsClosedShortOrCancelledWhileNothingCame(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $draft = $this->draft();
        $this->postJson($this->path($draft).'/cancel', null);
        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', $this->json()['status']);
        $this->postJson($this->path($draft).'/close', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft given up is not closed');
        self::assertSame(['order_draft_cancelled', []], $this->refusedWholeAs(), 'an unnumbered order is said as given up, never by its id');

        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $this->lineIds($id)[0], 'locationId' => $this->site, 'quantity' => '3']]]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($id).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'goods came: the order is closed, not cancelled');
        self::assertSame(['order_partly_received_closed', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');

        $this->postJson($this->path($id).'/close', null);

        self::assertResponseIsSuccessful();
        self::assertSame(['closed', '7.000'], [$this->json()['status'], $this->rows($this->json(), 'lines')[0]['outstanding'] ?? null]);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $this->lineIds($id)[0], 'locationId' => $this->site, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['order_not_open', ['reference']], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertSame(['purchase_order.cancelled', 'purchase_order.closed'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE action IN ('purchase_order.cancelled', 'purchase_order.closed') ORDER BY action"));
    }

    public function testEachMoveTakesItsOwnPermissionAndAnotherCompanysOrderIsNotThere(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $line = $this->lineIds($id)[0];

        $this->signedIn('reader', ['company.read']);
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'reading needs purchase.read');
        $this->signedIn('writer', self::WRITER);
        $this->postJson($this->path($id).'/receipts', ['receivedOn' => $this->today(), 'lines' => [['orderLineId' => $line, 'locationId' => $this->site, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'receiving needs purchase.receive');
        $this->signedIn('clerk', self::RECEIVER);
        $this->postJson($this->path($id).'/close', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'closing needs purchase.write');
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'drafting needs purchase.write');

        $globex = $this->createCompany('Globex', named: false);
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $this->createUser('globex@twes.local', self::PASSWORD, $globex, ['*'], 'owner');
        $this->login('globex@twes.local', self::PASSWORD);
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/purchase-orders/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s order is not there');
        $this->getJson($this->path($id));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor is a company one does not belong to');
    }

    /**
     * The printed order carries its prices, which are costs: a cost reader downloads it, across a watermark while it is a
     * draft and as it was sent once sent; anyone else is answered as if there were no such order.
     */
    public function testACostReaderPrintsTheOrderWithItsPricesAndNobodyElseFindsIt(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->draft();

        $this->client->request('GET', $this->path($id).'/pdf');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('content-type'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'), 'a priced order stays in no cache');
        self::assertStringContainsString('purchase-order-'.$id.'.pdf', (string) $response->headers->get('content-disposition'));
        $draft = (string) $response->getContent();
        self::assertStringStartsWith('%PDF-', $draft);
        foreach (['Bon de commande', 'BROUILLON', 'Quincaillerie du Sud', 'FRN-0001', 'VIS-6', '0,250', '2,500'] as $expected) {
            self::assertStringContainsString($expected, $draft);
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file'), 'an order is never stored');

        $this->postJson($this->path($id).'/send', null);
        self::assertResponseIsSuccessful();
        $number = $this->stringAt($this->json(), 'number');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($number.'.pdf', (string) $this->client->getResponse()->headers->get('content-disposition'));
        $sent = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($number, $sent);
        self::assertStringNotContainsString('BROUILLON', $sent);

        $this->signedIn('writer', self::WRITER);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'whoever may not read costs reads no printed price');
        $this->signedIn('buyer', self::BUYER);
        $this->client->request('GET', $this->path(self::ABSENT).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $globex = $this->createCompany('Globex', named: false);
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $this->createUser('globex@twes.local', self::PASSWORD, $globex, ['*'], 'owner');
        $this->login('globex@twes.local', self::PASSWORD);
        $this->client->request('GET', '/api/companies/'.$globex->getId()->toRfc4122().'/purchase-orders/'.$id.'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s order is not there');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor is a company one does not belong to');

        $this->sendJson('POST', '/api/auth/logout');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * A company may let whoever may not read costs print an order without them: no price, no net, no total and no vendor
     * code, which are costs too, and the page says « Sans prix » so nobody reads them as lost. A cost reader still prints
     * every price, and each order says whether its reader may print it, which the screen offers the PDF by.
     */
    public function testACompanyMayLetWhoeverMayNotReadCostsPrintAnOrderWithoutItsPrices(): void
    {
        $this->codes([new BarcodeLine(BarcodeRole::Supplier, new Barcode('SUD-VIS6'), 1, $this->vendorEntity($this->vendor))]);
        $this->signedIn('buyer', self::BUYER);
        $id = $this->draft();
        $prices = ['0,250', '2,500', 'SUD-VIS6'];

        $this->signedIn('writer', self::WRITER);
        $this->getJson($this->path($id));
        self::assertFalse($this->boolAt($this->json(), 'printable'), 'by default whoever may not read costs prints nothing');
        $this->getJson($this->path());
        self::assertSame([false], array_column($this->jsonList(), 'printable'), 'the list says the same');
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->companyChooses($this->company, 'purchase_order.print_for_non_cost_readers', 'without_prices');

        $this->getJson($this->path($id));
        self::assertTrue($this->boolAt($this->json(), 'printable'));
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('content-type'));
        $bare = (string) $response->getContent();
        foreach (['Bon de commande', 'Sans prix', 'VIS-6', 'Vis 6 mm', 'Quincaillerie du Sud'] as $expected) {
            self::assertStringContainsString($expected, $bare);
        }
        foreach ($prices as $cost) {
            self::assertStringNotContainsString($cost, $bare, 'a cost printed for whoever may not read it');
        }

        $this->signedIn('buyer', self::BUYER);
        $this->getJson($this->path($id));
        self::assertTrue($this->boolAt($this->json(), 'printable'));
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();
        $priced = (string) $this->client->getResponse()->getContent();
        foreach ($prices as $cost) {
            self::assertStringContainsString($cost, $priced, 'a cost reader still prints every price');
        }
        self::assertStringNotContainsString('Sans prix', $priced);

        $this->companyChooses($this->company, 'purchase_order.print_for_non_cost_readers', 'refused');
        $this->signedIn('writer', self::WRITER);
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A sent order prints as it was sent, as a quote does: its design, its language and the names of its units stay
     * whatever the company's settings become, unless the company keeps the names live or reprints in today's look. A draft, and an order sent before
     * orders kept how they print, read today's settings.
     */
    public function testASentOrderPrintsAsItWasSent(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $unit = fn (): string => $this->textOf('SELECT COALESCE(names->>\'fr\', name) FROM unit WHERE company_id = ? AND code = \'C62\'');
        $sentAs = $unit();

        $this->give('document.layout', 'modern');
        $this->give('document.language', 'en');
        $this->em()->getConnection()->executeStatement("UPDATE unit SET name = 'Pièce renommée', names = CAST(? AS jsonb) WHERE company_id = ? AND code = 'C62'", ['{"fr": "Pièce renommée", "en": "Renamed piece"}', $this->company->getId()]);

        $sent = $this->printed($id);
        self::assertStringContainsString('class="layout-classic"', $sent, 'the design it was sent with');
        self::assertStringContainsString('lang="fr"', $sent, 'the language it was sent in');
        self::assertStringContainsString('<td><bdi>'.$sentAs.'</bdi></td>', $sent, 'the unit named as it was sent');
        self::assertStringNotContainsString('Pièce renommée', $sent);
        self::assertStringNotContainsString('Renamed piece', $sent);

        $this->give('document.names_as_issued', false);
        self::assertStringContainsString('<td><bdi>Pièce renommée</bdi></td>', $this->printed($id), 'a company keeping names live prints today\'s, in the language the order was sent in');
        self::assertStringContainsString('class="layout-classic"', $this->printed($id), 'the names live, the look stays as sent');

        $this->give('document.look_as_issued', false);
        $today = $this->printed($id);
        self::assertStringContainsString('class="layout-modern"', $today, 'a company reprinting in today\'s look prints today\'s design');
        self::assertStringContainsString('lang="fr"', $today, 'in the language it was sent in: its content stays');
        $this->give('document.look_as_issued', true);

        $draft = $this->printed($this->draft());
        self::assertStringContainsString('class="layout-modern"', $draft, 'a draft prints as the settings say today');
        self::assertStringContainsString('lang="en"', $draft);

        $before = $this->sent([['productId' => $this->screws, 'quantity' => '2']]);
        $this->em()->getConnection()->executeStatement('UPDATE purchase_order SET print_settings = NULL, printed_names = NULL WHERE id = ?', [$before]);
        $old = $this->printed($before);
        self::assertStringContainsString('class="layout-modern"', $old, 'an order sent before orders kept how they print reads today\'s settings');
        self::assertStringContainsString('lang="en"', $old);
    }

    /** The company's printed note reaches the order as it reaches the invoice, the quote and the note, kept as it was sent. */
    public function testASentOrderPrintsTheCompanysNoteItWasSentWith(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $this->give('document.printed_notes', 'Merci de rappeler notre numéro de commande.');
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $this->give('document.printed_notes', 'Livraison le matin uniquement.');

        $sent = $this->printed($id);
        self::assertStringContainsString('Merci de rappeler notre numéro de commande.', $sent, 'the note it was sent with');
        self::assertStringNotContainsString('Livraison le matin uniquement.', $sent);
        self::assertStringContainsString('Livraison le matin uniquement.', $this->printed($this->draft()), 'a draft prints today\'s');
    }

    // docs/SPEC.md § 7, 2026-11-06 21:21: a sent order keeps the logo it was sent with, as it keeps its design.
    public function testASentOrderKeepsTheLogoAndWordingItWasSentWith(): void
    {
        $this->signedIn('buyer', self::BUYER);
        $this->companyLogo($this->company->getId(), self::RED_LOGO);
        $this->printedLabel(null, 'purchase_order.title', 'Commande-Alpha');
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $this->companyLogo($this->company->getId(), self::BLUE_LOGO);
        $this->printedLabel(null, 'purchase_order.title', null);
        $this->printedLabel($this->company->getId(), 'purchase_order.title', 'Commande-Beta');

        $sent = $this->printed($id);
        self::assertStringContainsString(self::RED_LOGO, $sent, 'the logo it was sent with');
        self::assertStringContainsString('Commande-Alpha', $sent, 'and the installation\'s wording of its title then');
        self::assertStringNotContainsString('Commande-Beta', $sent);
        $draft = $this->printed($this->draft());
        self::assertStringContainsString(self::BLUE_LOGO, $draft, 'a draft prints today\'s');
        self::assertStringContainsString('Commande-Beta', $draft);
        $this->give('document.look_as_issued', false);
        $today = $this->printed($id);
        self::assertStringContainsString(self::BLUE_LOGO, $today, 'in today\'s look, today\'s logo');
        self::assertStringContainsString('Commande-Beta', $today, 'and today\'s wording');
    }

    private function printed(string $id): string
    {
        $this->client->request('GET', $this->path($id).'/pdf');
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function give(string $key, int|bool|string $value): void
    {
        // The test client's requests reboot the kernel: the company is the one its entity manager holds now.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), $key, SettingLevel::Company, $value, null);
    }

    private function textOf(string $sql): string
    {
        $value = $this->em()->getConnection()->fetchOne($sql, [$this->company->getId()]);
        self::assertIsString($value);

        return $value;
    }

    public function testASwitchedOffModuleAnswersNotFound(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        $this->sendJson('PUT', $this->companyPath().'/modules/purchases', ['enabled' => false]);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/purchase-order-options/vendors');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request('GET', $this->path(self::ABSENT).'/pdf');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the printed order is the module\'s too');
    }

    public function testTheListSearchesTheVendorAndCountsEachStatus(): void
    {
        $now = self::heldNow();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $other = Vendor::create($company, 'FRN-0002', new VendorProfile('Électricité Générale'), $now);
        $this->em()->persist($other);
        $this->em()->flush();
        $this->signedIn('writer', self::WRITER);
        $this->draft();
        $sent = $this->sent([['productId' => $this->screws, 'quantity' => '1']]);
        $this->postJson($this->path(), ['vendorId' => $other->getId()->toRfc4122(), 'lines' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->path().'?q=electricite');
        self::assertSame(['Électricité Générale'], array_column($this->jsonList(), 'vendorName'));
        $this->getJson($this->path().'?status[]=sent');
        self::assertSame([$sent], array_column($this->jsonList(), 'id'));
        $this->getJson($this->path().'?vendorId[]='.$this->vendor.'&order[number]=asc');
        self::assertSame(['sent', 'draft'], array_column($this->jsonList(), 'status'), 'drafts carry no number and come last');

        $this->getJson($this->companyPath().'/purchase-order-status-counts');
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->json()['all']);
        self::assertSame(['draft' => 2, 'sent' => 1, 'partly_received' => 0, 'received' => 0, 'closed' => 0, 'cancelled' => 0, 'late' => 0], $this->json()['statuses']);
    }

    public function testTheListSortedByNumberCountsAsItsSeriesDoes(): void
    {
        $this->signedIn('writer', self::WRITER);
        $this->assertSortedByNumber('purchase_order', $this->path(), [$this->draft(), $this->draft(), $this->draft()]);
    }

    public function testThePickersOfferGoodsAndTellTheCostOnlyToWhoeverMayReadIt(): void
    {
        $this->signedIn('writer', self::WRITER);
        $this->getJson($this->companyPath().'/purchase-order-options/products');
        self::assertResponseIsSuccessful();
        $offered = array_column($this->jsonList(), null, 'reference');
        self::assertSame(['PEINT-1', 'VIS-6'], array_keys($offered), 'a service is not ordered from a vendor');
        self::assertArrayHasKey('costPrice', $offered['VIS-6']);
        self::assertSame([null, 'lot'], [$offered['VIS-6']['costPrice'], $offered['PEINT-1']['tracking'] ?? null]);
        self::assertSame([true, true], array_column($offered, 'goods'));
        // Asked by id, a service is told for what it is, so a screen adding it to an order leaves it out.
        $this->getJson($this->companyPath().'/purchase-order-options/products?ids[]='.$this->fitting.'&ids[]='.$this->screws);
        $goods = array_column($this->jsonList(), 'goods', 'reference');
        ksort($goods);
        self::assertSame(['POSE' => false, 'VIS-6' => true], $goods);
        // A new line says what its quantity counts before it is saved.
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertSame($piece?->getName(), $offered['VIS-6']['unitName'] ?? null);
        $this->getJson($this->companyPath().'/purchase-order-options/vendors?q=sud');
        self::assertSame(['FRN-0001'], array_column($this->jsonList(), 'number'));

        $this->signedIn('buyer', self::BUYER);
        $this->getJson($this->companyPath().'/purchase-order-options/products?q=vis');
        self::assertSame(['0.2500'], array_column($this->jsonList(), 'costPrice'));
    }

    public function testAReceiverIsOfferedTheOrdersPlacesWithEachLineAtItsProductsHome(): void
    {
        $this->postJson($this->companyPath().'/stock-locations', ['establishmentId' => $this->establishment(), 'parentId' => $this->site, 'kind' => 'rack', 'code' => 'R1', 'name' => 'Rayon 1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $rack = $this->stringAt($this->json(), 'id');
        static::getContainer()->get(KeepProductHomes::class)->set($this->company, Uuid::fromString($this->screws), Uuid::fromString($rack), null);
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10'], ['productId' => $this->paint, 'quantity' => '2']]);
        self::assertSame(['C62', 'C62'], array_column($this->rows($this->json(), 'lines'), 'unitCode'), 'a line says the unit it counts in');
        [$screws, $paint] = $this->lineIds($id);

        $this->signedIn('receiver', self::RECEIVER);
        $this->getJson($this->path($id).'/receiving');

        self::assertResponseIsSuccessful();
        $receiving = $this->json();
        self::assertSame(
            [[$this->site, null, true], [$rack, $this->site, false]],
            \array_map(static fn (array $place): array => [$place['id'] ?? null, $place['parentId'] ?? null, $place['isDefault'] ?? null], $this->rows($receiving, 'places')),
        );
        self::assertSame(['R1', 'Rayon 1'], [$this->rows($receiving, 'places')[1]['code'] ?? null, $this->rows($receiving, 'places')[1]['name'] ?? null]);
        self::assertSame(
            [['orderLineId' => $screws, 'locationId' => $rack], ['orderLineId' => $paint, 'locationId' => $this->site]],
            $this->rows($receiving, 'homes'),
            'a line arrives at its product\'s home, else at the establishment\'s own place',
        );
        self::assertTrue($receiving['asksCostBasis'] ?? null, 'the company leaves what the cost becomes to whoever receives');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.cost_on_receive', 'average', self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->path($id).'/receiving');
        self::assertFalse($this->json()['asksCostBasis'] ?? null, 'the company decides, so nobody receiving is asked');

        $this->signedIn('writer', self::WRITER);
        $this->getJson($this->path($id).'/receiving');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'only whoever may receive is told where goods go');
        $this->signedIn('receiver', self::RECEIVER);
        $this->getJson($this->path(self::ABSENT).'/receiving');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** A sent order keeps naming the product merged away, whose goods come in as the product kept: at that one's home. */
    public function testALineWhoseProductWasMergedAwaySinceArrivesAtTheHomeOfTheProductKept(): void
    {
        $this->postJson($this->companyPath().'/stock-locations', ['establishmentId' => $this->establishment(), 'parentId' => $this->site, 'kind' => 'rack', 'code' => 'R1', 'name' => 'Rayon 1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $rack = $this->stringAt($this->json(), 'id');
        static::getContainer()->get(KeepProductHomes::class)->set($this->company, Uuid::fromString($this->screws), Uuid::fromString($rack), null);
        $id = $this->sent([['productId' => $this->paint, 'quantity' => '2'], ['productId' => $this->screws, 'quantity' => '10']]);
        [$merged, $kept] = $this->lineIds($id);
        $this->em()->getConnection()->executeStatement('UPDATE product SET is_active = false, merged_into_id = ? WHERE id = ?', [$this->screws, $this->paint]);
        $this->em()->clear();

        $this->signedIn('receiver', self::RECEIVER);
        $this->getJson($this->path($id).'/receiving');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [['orderLineId' => $merged, 'locationId' => $rack], ['orderLineId' => $kept, 'locationId' => $rack]],
            $this->rows($this->json(), 'homes'),
        );
    }

    public function testAShopWhoseStockWasNeverOpenedIsOfferedItsOwnPlaceToReceiveInto(): void
    {
        // A company's first receipt can come before anyone opened its stock pages, which make the default place: the
        // receiver is offered it all the same, or the dialog offers nothing and refuses every line.
        $id = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $this->em()->getConnection()->executeStatement('DELETE FROM stock_location WHERE company_id = ?', [$this->company->getId()->toRfc4122()]);

        $this->signedIn('receiver', self::RECEIVER);
        $this->getJson($this->path($id).'/receiving');

        self::assertResponseIsSuccessful();
        $places = $this->rows($this->json(), 'places');
        self::assertSame([[null, true]], \array_map(static fn (array $place): array => [$place['parentId'] ?? null, $place['isDefault'] ?? null], $places));
        self::assertSame([$places[0]['id'] ?? null], array_column($this->rows($this->json(), 'homes'), 'locationId'), 'the line arrives at that place');
    }

    /**
     * « Dupliquer » gives a new draft carrying what was typed and none of what sending or receiving gave: a product merged
     * away since is named by the one kept, and every price is kept whoever copies, neither lost nor shown to someone who
     * may not read costs.
     */
    public function testDuplicatingAnOrderGivesANewDraftCarryingWhatWasTyped(): void
    {
        $now = self::heldNow();
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        // Read again: the requests of setUp rebooted the kernel and left the company detached.
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $twin = Product::create($company, 'VIS-6B', new ProductDetails('Vis 6 mm bis', null, ProductKind::Goods, '0.500'), $piece, null, [], $now);
        $this->em()->persist($twin);
        $this->em()->flush();
        $twinId = $twin->getId()->toRfc4122();
        $this->signedIn('buyer', self::BUYER);
        $this->postJson($this->path(), [
            'vendorId' => $this->vendor,
            'expectedOn' => self::dayOf($this->company, '-3 days'),
            'remarksPrinted' => 'Livrer le matin',
            'notesInternal' => 'Relancer vendredi',
            'lines' => [['productId' => $this->screws, 'quantity' => '10', 'unitPriceNet' => '0.300'], ['productId' => $twinId, 'quantity' => '4', 'description' => 'Vis inox', 'unitPriceNet' => '0.450']],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $original = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($original).'/send', null);
        self::assertResponseIsSuccessful();
        $sent = $this->json();
        // The second product merged away into the screws since the order was sent.
        $this->em()->getConnection()->executeStatement('UPDATE product SET is_active = false, merged_into_id = ? WHERE id = ?', [$this->screws, $twinId]);

        $this->postJson($this->path($original).'/duplicate', null);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $copy = $this->json();
        $copyId = $this->stringAt($copy, 'id');
        self::assertSame(['draft', null, null, null, false], [$copy['status'], $copy['number'], $copy['issueDate'], $copy['expectedOn'], $copy['late']], 'a copy starts on time');
        self::assertSame([$sent['vendorId'], $sent['establishmentId'], 'Livrer le matin', 'Relancer vendredi'], [$copy['vendorId'], $copy['establishmentId'], $copy['remarksPrinted'], $copy['notesInternal']]);
        $lines = $this->rows($copy, 'lines');
        self::assertSame([[$this->screws, '10.000', 'Vis 6 mm', '0.3000'], [$this->screws, '4.000', 'Vis inox', '0.4500']], \array_map(static fn (array $line): array => [$line['productId'] ?? null, $line['quantity'] ?? null, $line['description'] ?? null, $line['unitPriceNet'] ?? null], $lines), 'the product merged away is named by the one kept');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'purchase_order.created' AND entity_id = ? AND changes->>'duplicateOfPurchaseOrderId' = ?", [$copyId, $original]), 'audited as made from the order copied');
        $this->getJson($this->path($original));
        self::assertSame(['sent', $sent['number']], [$this->json()['status'], $this->json()['number']], 'the original is untouched');

        // Someone who may not read costs copies the prices without seeing them.
        $this->signedIn('writer', self::WRITER);
        $this->postJson($this->path($copyId).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $blind = $this->json();
        self::assertSame([null, null], array_column($this->rows($blind, 'lines'), 'unitPriceNet'), 'no price is shown to them');
        self::assertSame(['0.3000', '0.4500'], $this->em()->getConnection()->fetchFirstColumn('SELECT unit_price_net FROM purchase_order_line WHERE purchase_order_id = ? ORDER BY position', [$this->stringAt($blind, 'id')]), 'nor lost');

        $this->em()->getConnection()->executeStatement('UPDATE vendor SET is_active = false WHERE id = ?', [$this->vendor]);
        $this->postJson($this->path($original).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a vendor switched off since refuses the copy as it refuses a save');
        self::assertSame(['vendor_deactivated', ['number' => 'FRN-0001']], $this->refusalOf('vendorId'));
        $this->postJson($this->path(self::ABSENT).'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @param list<BarcodeLine> $lines the screws' codes from now on */
    private function codes(array $lines): void
    {
        $screws = $this->em()->find(Product::class, Uuid::fromString($this->screws));
        self::assertNotNull($screws);
        $screws->replaceBarcodes($lines, self::heldNow());
        self::inATransaction(fn () => $this->em()->flush());
    }

    /** A vendor as the entity manager holds it now: a request reboots the kernel and detaches what was read before. */
    private function vendorEntity(string $id): Vendor
    {
        $vendor = $this->em()->find(Vendor::class, Uuid::fromString($id));
        self::assertNotNull($vendor);

        return $vendor;
    }

    /** @param list<string> $permissions */
    private function signedIn(string $name, array $permissions): void
    {
        $email = $name.'@twes.local';
        if (false === $this->em()->getConnection()->fetchOne('SELECT 1 FROM "user" WHERE email = ?', [$email])) {
            $company = $this->em()->find(Company::class, $this->company->getId());
            self::assertNotNull($company);
            $this->createUser($email, self::PASSWORD, $company, $permissions, $name);
        }
        $this->login($email, self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    private function establishment(): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM establishment WHERE company_id = ? AND is_default', [$this->company->getId()]);
        self::assertIsString($id);

        return $id;
    }

    private function draft(): string
    {
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => [['productId' => $this->screws, 'quantity' => '10']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * An order not yet sent is deleted freely with its lines (docs/SPEC.md § 7, row 76), named by its vendor since it has
     * no number yet, and « Restaurer » puts every row back; a sent order is what the vendor holds, never a draft.
     */
    public function testADraftOrderGoesWithItsLinesAndComesBackWhileASentOneStays(): void
    {
        $this->signedIn('writer', self::WRITER);
        $draft = $this->draft();
        $rows = fn (): array => [
            $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM purchase_order WHERE id = ?', [$draft]),
            $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM purchase_order_line WHERE purchase_order_id = ? ORDER BY position', [$draft]),
        ];
        $before = $rows();
        self::assertCount(1, $before[1]);

        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'purchase_order', 'ids' => [$draft]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->json();
        self::assertSame(['purchase_order', [['id' => $draft, 'label' => 'FRN-0001 Quincaillerie du Sud']]], [$removal['subject'], $removal['items']]);
        self::assertSame([[], []], $rows(), 'nothing of the draft is left');
        $this->postJson($this->companyPath().'/record-removals/'.$this->stringAt($removal, 'id').'/restore', null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $rows());

        $sent = $this->sent([['productId' => $this->screws, 'quantity' => '10']]);
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'purchase_order', 'ids' => [$sent]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a sent order is no draft, so it answers as a stranger\'s would');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM purchase_order WHERE id = ?', [$sent]));
    }

    /** @param list<array<string, string>> $lines */
    private function sent(array $lines): string
    {
        $this->postJson($this->path(), ['vendorId' => $this->vendor, 'lines' => $lines]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/send', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @return list<string> */
    private function lineIds(string $orderId): array
    {
        $ids = $this->em()->getConnection()->fetchFirstColumn('SELECT id::text FROM purchase_order_line WHERE purchase_order_id = ? ORDER BY position', [$orderId]);

        return \array_map(static fn (mixed $id): string => \is_string($id) ? $id : self::fail('an id reads as text'), $ids);
    }

    /**
     * The objects listed under `$key`, each asserted to be one: PHPStan runs at max here.
     *
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $body, string $key): array
    {
        $rows = [];
        foreach ($this->arrayAt($body, $key) as $row) {
            self::assertIsArray($row, "$key holds objects");
            $rows[] = $this->section(['row' => $row], 'row');
        }

        return $rows;
    }

    private function text(string $sql): string
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsString($value, $sql);

        return $value;
    }

    private function today(): string
    {
        return self::dayOf($this->company);
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function path(?string $id = null): string
    {
        return $this->companyPath().'/purchase-orders'.(null === $id ? '' : '/'.$id);
    }
}
