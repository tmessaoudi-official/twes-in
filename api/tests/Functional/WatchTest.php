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
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Support\MakesMovedDocuments;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « À surveiller » (docs/SPEC.md § 7, 2026-09-24 12:10): the conditions true NOW, each with its figure, recomputed on
 * every read and never stored, so a condition dealt with leaves the list by itself. Each is shown only to a member
 * whose role grants its subject's permission, and only while its module is on; every threshold is a company setting.
 */
final class WatchTest extends ApiTestCase
{
    use MakesMovedDocuments;

    private Company $company;
    private string $establishmentId;
    private string $today;
    private string $customerId;
    /** @var array<string, string> product ids by reference */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->establishmentId = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
        $this->today = self::dayOf($this->company);

        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        foreach (['VIS' => 'Vis 6x40', 'COLLE' => 'Colle forte', 'GANT' => 'Gants', 'SCIE' => 'Scie égoïne'] as $reference => $name) {
            $product = Product::create($this->company, $reference, new ProductDetails($name, null, ProductKind::Goods, '10'), $piece, null, [], $now);
            $this->em()->persist($product);
            $this->products[$reference] = $product->getId()->toRfc4122();
        }
        $service = Product::create($this->company, 'POSE', new ProductDetails('Pose', null, ProductKind::Service, '50'), $piece, null, [], $now);
        $this->em()->persist($service);
        $this->products['POSE'] = $service->getId()->toRfc4122();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();

        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], $now);
        $this->em()->persist($customer);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
    }

    public function testWhatNeedsWatchingIsCountedBySubjectAndEachSubjectIsAPageOfRowsToActOn(): void
    {
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'payment.write', 'product.read', 'product.write', 'stock.read', 'stock.write']);

        $this->getJson($this->watch());
        self::assertResponseIsSuccessful();
        self::assertSame([0, []], [$this->countBesideTheCheck(), $this->subjects()], 'a quiet company: nothing to watch');

        // A customer 40 days late on one invoice, and VIS sold on it (so VIS is not "unsold").
        $invoiceId = $this->issuedInvoice('VIS');
        $amountDue = $this->stringAt($this->json(), 'amountDue');
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the watch reads it', 'UPDATE invoice SET due_date = ?::date - 40 WHERE id = ?', [$this->today, $invoiceId]);

        // VIS at its reorder point: 5 on hand, a point of 5. The invoice above already took one out, so six come in.
        $this->receive('VIS', '6');
        $this->sendJson('PUT', $this->company().'/products/'.$this->products['VIS'].'/reorder-points/'.$this->establishmentId, ['quantity' => '5', 'version' => $this->storedVersion('product', $this->products['VIS'])]);
        self::assertResponseIsSuccessful();

        // COLLE by lot: one lot expiring in 10 days, one in 60 (outside the 30-day window), one gone off yesterday.
        $this->track('COLLE');
        $this->receive('COLLE', '3', 'L-SOON', '+10 days');
        $this->receive('COLLE', '4', 'L-LATER', '+60 days');
        $this->receive('COLLE', '2', 'L-OLD', '-1 days');

        // GANT running out: 10 received, 9 delivered this month, so 1 left at 0.3 a day, about 3 days.
        $this->receive('GANT', '10');
        $this->deliver('GANT', '9');

        // SCIE and the service POSE were created long ago and never sold; only goods count as unsold.
        $this->em()->getConnection()->executeStatement('UPDATE product SET created_at = ?::date - 120 WHERE company_id = ?', [$this->today, $this->company->getId()->toRfc4122()]);

        $this->getJson($this->watch());
        self::assertResponseIsSuccessful();
        self::assertSame([
            ['invoices.late_customer', 1],
            ['invoices.unsold_products', 3],
            ['stock.reorder_point', 1],
            ['stock.running_out', 1],
            ['stock.lot_expired', 1],
            ['stock.lot_expiring', 1],
        ], $this->subjects());
        self::assertSame(8, $this->countBesideTheCheck(), 'the count is every row of every subject');
        self::assertArrayNotHasKey('items', $this->json(), 'the summary carries counts, never rows');

        self::assertSame([
            ['invoices.late_customer', $this->customerId, ['customer' => 'Carthage Conseil', 'invoices' => 1, 'amount' => $amountDue, 'currency' => 'TND', 'days' => 40]],
        ], $this->rows('invoices.late_customer'));
        self::assertSame([
            ['invoices.unsold_products', $this->products['COLLE'], ['product' => 'Colle forte', 'reference' => 'COLLE', 'days' => 120]],
            ['invoices.unsold_products', $this->products['GANT'], ['product' => 'Gants', 'reference' => 'GANT', 'days' => 120]],
            ['invoices.unsold_products', $this->products['SCIE'], ['product' => 'Scie égoïne', 'reference' => 'SCIE', 'days' => 120]],
        ], $this->rows('invoices.unsold_products'));
        self::assertSame([
            ['stock.reorder_point', $this->products['VIS'], ['product' => 'Vis 6x40', 'reference' => 'VIS', 'establishment' => 'Quincaillerie', 'onHand' => '5.000', 'point' => '5.000', 'unit' => 'Unité']],
        ], $this->rows('stock.reorder_point'));
        self::assertSame([
            ['stock.running_out', $this->products['GANT'], ['product' => 'Gants', 'reference' => 'GANT', 'onHand' => '1.000', 'unit' => 'Unité', 'days' => 3]],
        ], $this->rows('stock.running_out'));
        self::assertSame([
            ['stock.lot_expired', $this->products['COLLE'], ['product' => 'Colle forte', 'reference' => 'COLLE', 'lot' => 'L-OLD', 'expiresOn' => new \DateTimeImmutable($this->today)->modify('-1 days')->format('Y-m-d'), 'quantity' => '2.000', 'unit' => 'Unité', 'days' => -1]],
        ], $this->rows('stock.lot_expired'));
        self::assertSame([
            ['stock.lot_expiring', $this->products['COLLE'], ['product' => 'Colle forte', 'reference' => 'COLLE', 'lot' => 'L-SOON', 'expiresOn' => new \DateTimeImmutable($this->today)->modify('+10 days')->format('Y-m-d'), 'quantity' => '3.000', 'unit' => 'Unité', 'days' => 10]],
        ], $this->rows('stock.lot_expiring'));

        // Dealt with: the invoice paid, VIS restocked above its point. Both leave by themselves.
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/invoices/'.$invoiceId.'/payments', ['date' => $this->today, 'amount' => $amountDue, 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->receive('VIS', '1');

        $this->getJson($this->watch());
        self::assertSame(['invoices.unsold_products', 'stock.running_out', 'stock.lot_expired', 'stock.lot_expiring'], array_column($this->subjects(), 0));
    }

    public function testGoodsInQuarantineAreNotOnHandForTheReorderPointNorForWhatIsRunningOut(): void
    {
        // Only goods that can be sold keep a product off the list (audit 2026-10-06, D-3): VIS has 24, a point of 10 and
        // 20 put aside; GANT has 30, sells 0.3 a day, and 20 put aside leaves it about 3 days.
        $this->signedIn(['company.read', 'product.read', 'product.write', 'stock.read', 'stock.write']);
        $this->receive('VIS', '24');
        $this->sendJson('PUT', $this->company().'/products/'.$this->products['VIS'].'/reorder-points/'.$this->establishmentId, ['quantity' => '10', 'version' => $this->storedVersion('product', $this->products['VIS'])]);
        self::assertResponseIsSuccessful();
        $this->receive('GANT', '30');
        $this->deliver('GANT', '9');
        $site = $this->location();
        $aside = StockLocation::create($site->getEstablishment(), $site, StockLocationKind::Quarantine, 'Q1', 'Retours', self::heldNow());
        $this->em()->persist($aside);
        $this->em()->flush();
        foreach (['VIS', 'GANT'] as $reference) {
            $this->postJson($this->company().'/stock-movements', ['operation' => 'move', 'productId' => $this->products[$reference], 'locationId' => $site->getId()->toRfc4122(), 'toLocationId' => $aside->getId()->toRfc4122(), 'quantity' => '20']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        }

        self::assertSame([
            ['stock.reorder_point', $this->products['VIS'], ['product' => 'Vis 6x40', 'reference' => 'VIS', 'establishment' => 'Quincaillerie', 'onHand' => '4.000', 'point' => '10.000', 'unit' => 'Unité']],
        ], $this->rows('stock.reorder_point'));
        self::assertSame([
            ['stock.running_out', $this->products['GANT'], ['product' => 'Gants', 'reference' => 'GANT', 'onHand' => '1.000', 'unit' => 'Unité', 'days' => 3]],
        ], $this->rows('stock.running_out'));
    }

    /** stock.quarantine_on_hand « counted »: goods put aside keep a product off the reorder point and off what runs out. */
    public function testWhereTheCompanyCountsQuarantineOnHandGoodsPutAsideKeepAProductOffTheList(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write', 'stock.read', 'stock.write']);
        $this->em()->persist(new Setting(SettingAddress::company($this->managed()), 'stock.quarantine_on_hand', 'counted', self::heldNow()));
        $this->em()->flush();
        $this->receive('VIS', '24');
        $this->sendJson('PUT', $this->company().'/products/'.$this->products['VIS'].'/reorder-points/'.$this->establishmentId, ['quantity' => '10', 'version' => $this->storedVersion('product', $this->products['VIS'])]);
        self::assertResponseIsSuccessful();
        $this->receive('GANT', '30');
        $this->deliver('GANT', '9');
        $site = $this->location();
        $aside = StockLocation::create($site->getEstablishment(), $site, StockLocationKind::Quarantine, 'Q1', 'Retours', self::heldNow());
        $this->em()->persist($aside);
        $this->em()->flush();
        foreach (['VIS', 'GANT'] as $reference) {
            $this->postJson($this->company().'/stock-movements', ['operation' => 'move', 'productId' => $this->products[$reference], 'locationId' => $site->getId()->toRfc4122(), 'toLocationId' => $aside->getId()->toRfc4122(), 'quantity' => '20']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        }

        self::assertSame([], $this->rows('stock.reorder_point'));
        self::assertSame([], $this->rows('stock.running_out'));
    }

    /**
     * A company may give every product a reorder point of its own in each establishment where it keeps stock of it and
     * none was set: off by default, so a product with no point raises nothing, as before. Once on, VIS, 4 on hand and
     * no point, is at the company's 5; GANT, 20, is above it; COLLE keeps its own point of 2, which wins; SCIE was never
     * stocked here and the second establishment never held anything, so neither is watched; LIME's stock is no longer
     * kept, so it is never counted.
     */
    public function testACompanysDefaultReorderPointWatchesTheProductsWithNoPointWhereTheirStockIsKept(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write', 'stock.read', 'stock.write']);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $lime = Product::create($this->managed(), 'LIME', new ProductDetails('Lime', null, ProductKind::Goods, '8'), $piece, null, [], self::heldNow());
        $this->em()->persist($lime);
        $this->em()->persist(Establishment::create($this->managed(), 'SFAX', 'Sfax', false, self::heldNow()));
        $this->em()->flush();
        $this->products['LIME'] = $lime->getId()->toRfc4122();
        $this->receive('VIS', '4');
        $this->receive('GANT', '20');
        $this->receive('COLLE', '3');
        $this->receive('LIME', '1');
        $this->sendJson('PUT', $this->company().'/products/'.$this->products['COLLE'].'/reorder-points/'.$this->establishmentId, ['quantity' => '2', 'version' => $this->storedVersion('product', $this->products['COLLE'])]);
        self::assertResponseIsSuccessful();
        $this->em()->persist(new Setting(SettingAddress::product($this->managed(), $lime->getId()), 'article.stock_tracking', false, self::heldNow()));
        $this->em()->persist(new Setting(SettingAddress::company($this->managed()), 'stock.default_reorder_point', '5', self::heldNow()));
        $this->em()->flush();

        self::assertSame([], $this->rows('stock.reorder_point'), 'a quantity given but the default not switched on: a product with no point is not watched');

        $this->em()->persist(new Setting(SettingAddress::company($this->managed()), 'stock.default_reorder_point_applies', true, self::heldNow()));
        $this->em()->flush();

        self::assertSame([
            ['stock.reorder_point', $this->products['VIS'], ['product' => 'Vis 6x40', 'reference' => 'VIS', 'establishment' => 'Quincaillerie', 'onHand' => '4.000', 'point' => '5.000', 'unit' => 'Unité']],
        ], $this->rows('stock.reorder_point'));
    }

    public function testAProductBelowZeroAtAPlaceIsWatchedWithOrWithoutAReorderPointUntilItIsCounted(): void
    {
        // A sale is never blocked (2026-10-21 18:24), so a place goes below zero; the subject reads every product there,
        // not only those with a reorder point (2026-10-28 00:13). VIS sold 3 with none received, GANT switched off at -1,
        // SCIE received 5 and sold 2, so it stays off the list; a second place's +5 does not hide VIS's -3.
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        $site = $this->location();
        $shelf = StockLocation::create($site->getEstablishment(), $site, StockLocationKind::Rack, 'E2', 'Étagère 2', self::heldNow());
        $this->em()->persist($shelf);
        $this->em()->flush();
        $this->postJson($this->company().'/stock-movements', ['operation' => 'receive', 'productId' => $this->products['VIS'], 'locationId' => $shelf->getId()->toRfc4122(), 'quantity' => '5']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->deliver('VIS', '3');
        $this->deliver('GANT', '1');
        $this->receive('SCIE', '5');
        $this->deliver('SCIE', '2');
        $this->em()->getConnection()->executeStatement('UPDATE product SET is_active = false WHERE id = ?', [$this->products['GANT']]);

        $this->getJson($this->watch());
        self::assertResponseIsSuccessful();
        self::assertSame([['stock.below_zero', 2]], $this->subjects(), 'no reorder point anywhere, and still watched');
        $place = $site->getCode().' — '.$site->getName();
        self::assertSame([
            ['stock.below_zero', $this->products['VIS'], ['product' => 'Vis 6x40', 'reference' => 'VIS', 'establishment' => 'Quincaillerie', 'location' => $place, 'locationId' => $site->getId()->toRfc4122(), 'onHand' => '-3.000', 'unit' => 'Unité']],
            ['stock.below_zero', $this->products['GANT'], ['product' => 'Gants', 'reference' => 'GANT', 'establishment' => 'Quincaillerie', 'location' => $place, 'locationId' => $site->getId()->toRfc4122(), 'onHand' => '-1.000', 'unit' => 'Unité']],
        ], $this->rows('stock.below_zero'), 'the most short first, each at its own place');

        // Counted: what is really there is what is on hand, and the place leaves the list by itself.
        $this->postJson($this->company().'/stock-movements', ['operation' => 'count', 'productId' => $this->products['VIS'], 'locationId' => $site->getId()->toRfc4122(), 'quantity' => '2']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame(['GANT'], \array_map(static fn (array $row): mixed => \is_array($row[2]) ? $row[2]['reference'] : null, $this->rows('stock.below_zero')));

        // A role without the stock is shown none of it.
        $this->sendJson('POST', '/api/auth/logout');
        $this->signedIn(['company.read', 'product.read'], 'clerk@twes.local', 'clerk');
        $this->getJson($this->watch().'/stock.below_zero');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAProductWhoseStockIsNoLongerKeptLeavesWhatIsBelowZero(): void
    {
        // Four products sold short, then stock no longer kept of three: tracking off for the product, for its category,
        // or the product turned into a service. A count of them is refused (`not_stocked`), so listed they would stay
        // for ever: the subject reads only what the stock screens call stocked.
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        foreach (['VIS', 'GANT', 'COLLE', 'SCIE'] as $reference) {
            $this->deliver($reference, '1');
        }
        self::assertSame(['COLLE', 'GANT', 'SCIE', 'VIS'], $this->belowZero(), 'all four, while stock is kept of them');

        $now = self::heldNow();
        $this->em()->persist(new Setting(SettingAddress::product($this->managed(), Uuid::fromString($this->products['VIS'])), 'article.stock_tracking', false, $now));
        $gloves = ProductCategory::create($this->managed(), 'Protection', null, $now);
        $this->em()->persist($gloves);
        $this->em()->flush();
        $this->em()->persist(new Setting(SettingAddress::productCategory($this->managed(), $gloves->getId()), 'article.stock_tracking', false, $now));
        $this->em()->flush();
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE product SET category_id = ? WHERE id = ?', [$gloves->getId()->toRfc4122(), $this->products['GANT']]);
        $connection->executeStatement("UPDATE product SET kind = 'service' WHERE id = ?", [$this->products['COLLE']]);

        self::assertSame(['SCIE'], $this->belowZero(), 'off for the product, for its category, or a service: no longer stocked');
        $this->getJson($this->watch());
        self::assertSame([['stock.below_zero', 1]], $this->subjects(), 'and counted as listed');

        // Off for the company, on for one product: that product's stock is kept, and only it is listed.
        $connection->executeStatement("UPDATE setting SET value = 'false' WHERE level = 'company' AND level_id = ? AND key = 'article.stock_tracking'", [$this->company->getId()->toRfc4122()]);
        $connection->executeStatement("UPDATE setting SET value = 'true' WHERE level = 'product' AND level_id = ? AND key = 'article.stock_tracking'", [$this->company->getId()->toRfc4122().'/'.$this->products['VIS']]);
        self::assertSame(['VIS'], $this->belowZero(), 'kept again, it is listed again');
    }

    /** Nothing honest clears the row of goods whose stock is no longer kept: a count, a loss or a move of them is refused. */
    public function testAProductWhoseStockIsNoLongerKeptLeavesEveryStockSubject(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write', 'stock.read', 'stock.write']);
        $this->track('COLLE');
        $this->receive('COLLE', '2', 'L-OLD', '-1 days');
        $this->receive('COLLE', '3', 'L-SOON', '+10 days');
        $this->receive('GANT', '10');
        $this->deliver('GANT', '9');
        $this->sendJson('PUT', $this->company().'/products/'.$this->products['VIS'].'/reorder-points/'.$this->establishmentId, ['quantity' => '10', 'version' => $this->storedVersion('product', $this->products['VIS'])]);
        self::assertResponseIsSuccessful();
        $listed = fn (): array => \array_map(fn (string $kind): int => \count($this->rows($kind)), ['stock.lot_expired', 'stock.lot_expiring', 'stock.reorder_point', 'stock.running_out']);
        self::assertSame([1, 1, 1, 1], $listed(), 'while stock is kept of them');

        foreach (['VIS', 'GANT', 'COLLE'] as $reference) {
            $this->em()->persist(new Setting(SettingAddress::product($this->managed(), Uuid::fromString($this->products[$reference])), 'article.stock_tracking', false, self::heldNow()));
        }
        $this->em()->flush();

        self::assertSame([0, 0, 0, 0], $listed());
        $this->getJson($this->watch());
        self::assertSame([], $this->subjects(), 'and counted as listed');
    }

    public function testTheStockTabsBelowZeroHoldsTheSubjectsRows(): void
    {
        // The subject links the stock tab's « Sous zéro » as holding the same rows: one subject, one answer. A level of a
        // product whose stock is no longer kept leaves both together, and the tab's « no » takes it, so yes and no still
        // split the whole list.
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        $this->receive('COLLE', '2');
        foreach (['VIS', 'GANT', 'SCIE'] as $reference) {
            $this->deliver($reference, '1');
        }
        $this->em()->persist(new Setting(SettingAddress::product($this->managed(), Uuid::fromString($this->products['VIS'])), 'article.stock_tracking', false, self::heldNow()));
        $this->em()->flush();

        self::assertSame(['GANT', 'SCIE'], $this->belowZero());
        self::assertSame(['GANT', 'SCIE'], $this->stockTab('yes'), 'the tab holds the subject\'s rows');
        self::assertSame(['COLLE', 'VIS'], $this->stockTab('no'), 'and the rest');
    }

    public function testThePaceAProductRunsOutAtIsReadOverTheDaysTheCompanyChose(): void
    {
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        // 10 received, 9 delivered today, 1 left: at the pace of 30 days it lasts 3 days, at the pace of 10 days 1.
        $this->receive('GANT', '10');
        $this->deliver('GANT', '9');
        $days = fn (): array => \array_map(static fn (array $row): mixed => \is_array($row[2]) ? $row[2]['days'] : null, $this->rows('stock.running_out'));
        self::assertSame([3], $days());

        $this->em()->persist(new Setting(SettingAddress::company($this->managed()), 'watch.pace_days', 10, self::heldNow()));
        $this->em()->flush();
        self::assertSame([1], $days(), 'the pace is the company\'s window, the count and the rows alike');
        $this->getJson($this->watch());
        self::assertSame([['stock.running_out', 1]], $this->subjects());
    }

    public function testAMovementTakenBackSetsNoPace(): void
    {
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        $this->receive('GANT', '1');
        $this->receive('GANT', '9');
        // Nine received by mistake and taken back did not leave as a sale: one on hand, and nothing gone at any pace.
        $this->takeBack($this->lastMovementOf('GANT'));
        self::assertSame([], $this->rows('stock.running_out'));

        // Seven on hand after 28 gone stays clear of the default seven days' lead over thirty (7 x 30 >= 28 x 7); the three
        // lost by mistake would tip it (7 x 30 < 31 x 7) if they still counted once taken back.
        $this->receive('VIS', '35');
        $this->lose('VIS', '28');
        $this->lose('VIS', '3');
        self::assertSame([$this->products['VIS']], array_column($this->rows('stock.running_out'), 1), 'a loss sets the pace');
        $this->takeBack($this->lastMovementOf('VIS'));
        self::assertSame([], $this->rows('stock.running_out'), 'a loss taken back never happened');
    }

    /** A cancelled delivery note put its goods back: they never left, so they hurry nobody into ordering more. */
    public function testGoodsACancelledDeliveryNoteBroughtBackSetNoPace(): void
    {
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        // Twenty on hand of each and a hundred gone: 20 x 30 < 100 x 7, inside the default seven days' lead.
        foreach (['GANT' => '120', 'VIS' => '20'] as $reference => $received) {
            $this->receive($reference, $received);
            $this->deliver($reference, '100');
        }
        $cancelled = $this->em()->getRepository(StockMovement::class)->findOneBy(['product' => $this->products['VIS'], 'sourceType' => StockMovement::SOURCE_DELIVERY_NOTE]);
        self::assertNotNull($cancelled);
        $this->em()->persist(StockMovement::returnOfNote([$cancelled], self::heldNow()));
        self::inATransaction(fn () => $this->em()->flush());

        self::assertSame([$this->products['GANT']], array_column($this->rows('stock.running_out'), 1), 'only the goods still gone set a pace');
    }

    private function lose(string $reference, string $quantity): void
    {
        $this->postJson($this->company().'/stock-movements', ['operation' => 'loss', 'productId' => $this->products[$reference], 'locationId' => $this->location()->getId()->toRfc4122(), 'quantity' => $quantity, 'reason' => 'broken']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testTheDaysAChequeOrTraiteIsWatchedAheadOfItsDayAreTheCompanys(): void
    {
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'payment.write', 'product.read']);
        $invoiceId = $this->issuedInvoice('VIS');
        $nine = new \DateTimeImmutable($this->today)->modify('+9 days')->format('Y-m-d');
        $this->postJson($this->company().'/invoices/'.$invoiceId.'/instruments', ['kind' => 'check', 'amount' => '1', 'dueOn' => $nine, 'number' => 'CHQ-9']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        $this->getJson($this->watch());
        self::assertSame([], $this->subjects(), 'nine days ahead is outside the seven days kept by default');

        // Ten days, today included, reach the ninth day ahead.
        $this->em()->persist(new Setting(SettingAddress::company($this->managed()), 'watch.instruments_days', 10, self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->watch());
        self::assertSame([['invoices.instruments_due', 1]], $this->subjects());
        self::assertCount(1, $this->rows('invoices.instruments_due'), 'the rows read the same window as the count');
    }

    public function testAChequeOrTraiteFallenDueIsASubjectUntilItIsCashedOrComesBackUnpaid(): void
    {
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'payment.write', 'product.read']);
        $invoiceId = $this->issuedInvoice('VIS');
        $number = $this->em()->getConnection()->fetchOne('SELECT number FROM invoice WHERE id = ?', [$invoiceId]);
        $instruments = $this->company().'/invoices/'.$invoiceId.'/instruments';
        $edge = new \DateTimeImmutable($this->today)->modify('+6 days')->format('Y-m-d');
        $beyond = new \DateTimeImmutable($this->today)->modify('+7 days')->format('Y-m-d');

        // « This week » is seven days, today included (audit 2026-10-06, H-b10): due today and due in six days are in
        // it; due in seven is not.
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '1', 'dueOn' => $this->today, 'bank' => 'BT', 'number' => 'CHQ-1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $dueToday = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments, ['kind' => 'check', 'amount' => '1', 'dueOn' => $edge, 'number' => 'CHQ-2']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $weekEnd = $this->stringAt($this->json(), 'id');
        $this->postJson($instruments, ['kind' => 'draft', 'amount' => '2', 'dueOn' => $beyond, 'number' => 'TR-1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $later = $this->stringAt($this->json(), 'id');

        $this->getJson($this->watch());
        self::assertSame([['invoices.instruments_due', 2]], $this->subjects(), 'today and in six days; the invoice itself is not late');
        self::assertSame([
            ['invoices.instruments_due', $invoiceId, ['customer' => 'Carthage Conseil', 'invoice' => $number, 'kind' => 'check', 'number' => 'CHQ-1', 'bank' => 'BT', 'amount' => '1.000', 'currency' => 'TND', 'days' => 0]],
            ['invoices.instruments_due', $invoiceId, ['customer' => 'Carthage Conseil', 'invoice' => $number, 'kind' => 'check', 'number' => 'CHQ-2', 'bank' => '', 'amount' => '1.000', 'currency' => 'TND', 'days' => -6]],
        ], $this->rows('invoices.instruments_due'));

        // The traite's day was three days ago: it is the oldest; a deposited one is still open.
        $this->em()->getConnection()->executeStatement('UPDATE payment_instrument SET due_on = ?::date - 3 WHERE id = ?', [$this->today, $later]);
        $this->postJson($instruments.'/'.$later.'/deposit', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->watch());
        self::assertSame([['invoices.instruments_due', 3]], $this->subjects());
        self::assertSame([3, 0, -6], \array_map(static fn (array $row): mixed => \is_array($row[2]) ? $row[2]['days'] : null, $this->rows('invoices.instruments_due')), 'oldest due day first');

        // Another company's cheque, also fallen due: the raw SQL bypasses the company filter, so only its own predicate keeps it out.
        $other = $this->createCompany('Autre');
        $this->em()->getConnection()->executeStatement(
            'INSERT INTO payment_instrument (id, invoice_id, company_id, kind, amount, due_on, bank, number, status, created_at, updated_at)
             SELECT ?, invoice_id, ?, kind, amount, due_on, bank, number, status, created_at, updated_at FROM payment_instrument WHERE id = ?',
            [Uuid::v7()->toRfc4122(), $other->getId()->toRfc4122(), $dueToday],
        );
        $this->getJson($this->watch());
        self::assertSame([['invoices.instruments_due', 3]], $this->subjects(), 'the other company\'s row is in neither the count');
        self::assertCount(3, $this->rows('invoices.instruments_due'), 'nor the rows');

        // Without invoice.read the subject is not there.
        $this->sendJson('POST', '/api/auth/logout');
        $this->signedIn(['company.read', 'product.read'], 'keeper@twes.local', 'keeper');
        $this->getJson($this->watch());
        self::assertSame([], $this->subjects());
        $this->getJson($this->watch().'/invoices.instruments_due');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('POST', '/api/auth/logout');

        // Cashed, then unpaid: each leaves the list.
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($instruments.'/'.$dueToday.'/cash', null);
        self::assertResponseIsSuccessful();
        $this->postJson($instruments.'/'.$later.'/unpaid', null);
        self::assertResponseIsSuccessful();
        $this->postJson($instruments.'/'.$weekEnd.'/cash', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->watch());
        self::assertSame([], $this->subjects(), 'a cashed cheque is money, an unpaid traite is a record: neither is left to watch');
    }

    public function testASubjectIsPagedInAStableOrderWithItsWholeTotal(): void
    {
        $this->signedIn(['company.read', 'product.read', 'stock.read', 'stock.write']);
        $this->track('COLLE');
        // Five lots on one product expiring the same day: every sort key but the last ties, so only a total order
        // keeps the pages from repeating or dropping one.
        foreach (['L-A', 'L-B', 'L-C', 'L-D', 'L-E'] as $lot) {
            $this->receive('COLLE', '1', $lot, '+5 days');
        }

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $this->getJson($this->watch().'/stock.lot_expiring?itemsPerPage=2&page='.$page);
            self::assertResponseIsSuccessful();
            self::assertSame(5, $this->jsonPage()['totalItems'], 'the total is the whole, whatever the page');
            foreach ($this->jsonList() as $row) {
                $lot = $this->section($row, 'params')['lot'] ?? null;
                self::assertIsString($lot, 'every row names its lot');
                $seen[] = $lot;
            }
        }
        self::assertCount(5, $seen);
        self::assertSame($seen, array_values(array_unique($seen)), 'no row on two pages');
        self::assertEqualsCanonicalizing(['L-A', 'L-B', 'L-C', 'L-D', 'L-E'], $seen, 'no row on none');

        $this->getJson($this->watch().'/stock.lot_expiring?itemsPerPage=2&page=4');
        self::assertSame([], $this->jsonList(), 'past the last page: nothing, not an error');
    }

    public function testEachThresholdIsACompanySetting(): void
    {
        $this->signedIn(['company.read', 'company.settings', 'invoice.read', 'invoice.write', 'invoice.issue', 'product.read', 'stock.read', 'stock.write']);
        $invoiceId = $this->issuedInvoice('VIS');
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the watch reads it', 'UPDATE invoice SET due_date = ?::date - 40 WHERE id = ?', [$this->today, $invoiceId]);
        $this->track('COLLE');
        $this->receive('COLLE', '3', 'L-LATER', '+60 days');
        $this->receive('GANT', '10');
        $this->deliver('GANT', '9');
        $this->em()->getConnection()->executeStatement('UPDATE product SET created_at = ?::date - 120 WHERE company_id = ?', [$this->today, $this->company->getId()->toRfc4122()]);

        $now = self::heldNow();
        foreach (['watch.late_after_days' => 60, 'watch.unsold_after_days' => 180, 'watch.lot_expiry_days' => 90, 'watch.lead_days' => 2] as $key => $value) {
            $this->em()->persist(new Setting(SettingAddress::company($this->managed()), $key, $value, $now));
        }
        $this->em()->flush();

        $this->getJson($this->watch());
        self::assertResponseIsSuccessful();
        self::assertSame(['stock.below_zero', 'stock.lot_expiring'], array_column($this->subjects(), 0), '40 days late is under 60; 120 days unsold is under 180; 3 days of gloves is over 2; a lot in 60 days is within 90; VIS invoiced with none in stock is below zero, which no threshold softens');
    }

    public function testEachSubjectIsShownToWhoMayReadItWhileItsModuleIsOn(): void
    {
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'stock.read', 'stock.write'], 'writer@twes.local');
        $invoiceId = $this->issuedInvoice('VIS');
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the watch reads it', 'UPDATE invoice SET due_date = ?::date - 40 WHERE id = ?', [$this->today, $invoiceId]);
        $this->track('COLLE');
        $this->receive('COLLE', '3', 'L-SOON', '+10 days');
        $this->sendJson('POST', '/api/auth/logout');

        $this->signedIn(['company.read', 'stock.read'], 'keeper@twes.local', 'keeper');
        $this->getJson($this->watch());
        self::assertSame(['stock.below_zero', 'stock.lot_expiring'], array_column($this->subjects(), 0), 'no invoice.read: no late customer; VIS invoiced with none in stock is below zero');
        self::assertSame(2, $this->countBesideTheCheck(), 'and none in the count');
        $this->getJson($this->watch().'/invoices.late_customer');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a subject the role may not read is not there, whoever asks by name');
        $this->getJson($this->watch().'/stock.lot_expiring');
        self::assertResponseIsSuccessful();
        $this->sendJson('POST', '/api/auth/logout');

        $this->signedIn(['company.read', 'invoice.read'], 'clerk@twes.local', 'clerk');
        $this->getJson($this->watch());
        self::assertSame(['invoices.late_customer'], array_column($this->subjects(), 0), 'no stock.read: no lot');
        $this->getJson($this->watch().'/stock.lot_expiring');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->watch().'/no.such_subject');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a subject that does not exist is a 404, never a 500');
        $this->sendJson('POST', '/api/auth/logout');

        $this->signedIn(['invoice.read'], 'outsider@twes.local', 'outsider');
        $this->getJson($this->watch());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the list is read with company.read');
        $this->getJson($this->watch().'/invoices.late_customer');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'and so is each subject');
        $this->sendJson('POST', '/api/auth/logout');

        $this->em()->persist(ModuleState::of($this->managed(), 'inventory', false, self::heldNow()));
        $this->em()->flush();
        $this->login('writer@twes.local', 'password-1234');
        $this->getJson($this->watch());
        self::assertSame(['invoices.late_customer'], array_column($this->subjects(), 0), 'inventory switched off: no stock subject');
        $this->getJson($this->watch().'/stock.lot_expiring');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor by name');
    }

    /**
     * Each subject of the summary as kind and count, but every « À vérifier »: the records here lack what it asks for
     * (a product its codes, a business customer its number), and each subject's own check test reads it.
     *
     * @return list<array{mixed, mixed}>
     */
    private function subjects(): array
    {
        return array_values(array_filter($this->everySubject(), static fn (array $subject): bool => !self::isCheck($subject[0])));
    }

    /** The summary's count less what « À vérifier » adds to it, which {@see subjects()} leaves out. */
    private function countBesideTheCheck(): int
    {
        $count = $this->json()['count'] ?? null;
        self::assertIsInt($count);
        foreach ($this->everySubject() as [$kind, $subjectCount]) {
            if (self::isCheck($kind)) {
                self::assertIsInt($subjectCount);
                $count -= $subjectCount;
            }
        }

        return $count;
    }

    /** Whether a kind is one of the « À vérifier » subjects, which every subject that has one names `<subject>.to_check`. */
    private static function isCheck(mixed $kind): bool
    {
        return \is_string($kind) && str_ends_with($kind, '.to_check');
    }

    /** @return list<array{mixed, mixed}> each subject of the summary as kind and count */
    private function everySubject(): array
    {
        $subjects = $this->json()['subjects'] ?? null;
        self::assertIsArray($subjects);

        return array_values(\array_map(static fn (mixed $subject): array => \is_array($subject) ? [$subject['kind'] ?? null, $subject['count'] ?? null] : [null, null], $subjects));
    }

    /** @return list<array{mixed, mixed, mixed}> the rows of one subject, as kind, subject and figures */
    private function rows(string $kind): array
    {
        $this->getJson($this->watch().'/'.$kind);
        self::assertResponseIsSuccessful();

        return \array_map(static fn (array $row): array => [$row['kind'] ?? null, $row['subjectId'] ?? null, $row['params'] ?? null], $this->jsonList());
    }

    /** @return list<mixed> the references below zero, as the subject orders them */
    private function belowZero(): array
    {
        return \array_map(static fn (array $row): mixed => \is_array($row[2]) ? $row[2]['reference'] ?? null : null, $this->rows('stock.below_zero'));
    }

    /** @return list<string> the references the stock tab's « Sous zéro » answers, `yes` or `no`, sorted */
    private function stockTab(string $answer): array
    {
        $this->getJson($this->company().'/stock-levels?negative='.$answer);
        self::assertResponseIsSuccessful();
        $references = \array_map(fn (array $row): string => $this->stringAt($row, 'productReference'), $this->jsonList());
        sort($references);

        return $references;
    }

    private function issuedInvoice(string $reference): string
    {
        $this->postJson($this->company().'/invoices', [
            'customerId' => $this->customerId, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null,
            'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null,
            'documentTaxComponentIds' => null, 'lines' => [['productId' => $this->products[$reference], 'quantity' => '1']],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->company().'/invoices/'.$id.'/issue', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function receive(string $reference, string $quantity, ?string $lot = null, ?string $expiresIn = null): void
    {
        $body = ['operation' => 'receive', 'productId' => $this->products[$reference], 'locationId' => $this->location()->getId()->toRfc4122(), 'quantity' => $quantity];
        if (null !== $lot) {
            $body += ['lotCode' => $lot, 'lotExpiresOn' => new \DateTimeImmutable($this->today)->modify($expiresIn ?? '+0 days')->format('Y-m-d')];
        }
        $this->postJson($this->company().'/stock-movements', $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
    }

    /** Stock leaves only through a validated delivery note; the movement it writes is what is recorded here. */
    private function deliver(string $reference, string $quantity): void
    {
        $location = $this->location();
        $product = $this->em()->find(Product::class, $this->products[$reference]);
        self::assertNotNull($product);
        $this->em()->persist(StockMovement::delivery($product, $location, $quantity, $this->aDeliveryNoteAt($location), self::heldNow()));
        self::inATransaction(fn () => $this->em()->flush());
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM stock_movement WHERE product_id = ? AND kind = 'out'", [$this->products[$reference]]), 'the delivery was recorded');
    }

    private function takeBack(string $movementId): void
    {
        $this->postJson($this->company()."/stock-movements/$movementId/reversal", []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
    }

    private function lastMovementOf(string $reference): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM stock_movement WHERE product_id = ? ORDER BY at DESC, id DESC LIMIT 1', [$this->products[$reference]]);
        self::assertIsString($id);

        return $id;
    }

    private function track(string $reference): void
    {
        $product = $this->em()->find(Product::class, $this->products[$reference]);
        self::assertNotNull($product);
        $product->track(ProductTracking::Lot, self::heldNow());
        $this->em()->flush();
    }

    /** The establishment's default location, which the first read of the locations lays out. */
    private function location(): StockLocation
    {
        $this->getJson($this->company().'/stock-locations');
        self::assertResponseIsSuccessful();
        $location = $this->em()->find(StockLocation::class, $this->stringAt($this->jsonList()[0], 'id'));
        self::assertInstanceOf(StockLocation::class, $location);

        return $location;
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions, string $email = 'owner@twes.local', string $role = 'watcher'): void
    {
        $this->createUser($email, 'password-1234', $this->managed(), $permissions, $role);
        $this->login($email, 'password-1234');
    }

    /** The company as the entity manager knows it now: the test client reboots the kernel between requests. */
    private function managed(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);

        return $company;
    }

    private function watch(): string
    {
        return $this->company().'/watch';
    }

    private function company(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
