<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\ListLimits;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * What is on hand of each product asked for, all locations together: how a screen shows the stock of a product's
 * substitutes without reading every location.
 */
final class StockTotalsTest extends ApiTestCase
{
    private Company $company;
    private string $laptopId;
    private string $mouseId;
    private string $idleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $products = [];
        foreach ([['ART-001', 'Portable'], ['ART-002', 'Souris'], ['ART-003', 'Tapis']] as [$reference, $name]) {
            $product = Product::create($this->company, $reference, new ProductDetails($name, null, ProductKind::Goods, '10'), $piece, null, [], $now);
            $this->em()->persist($product);
            $products[] = $product;
        }
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->flush();
        [$this->laptopId, $this->mouseId, $this->idleId] = \array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), $products);
        $this->createUser('keeper@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'keeper');
        $this->createUser('nobody@twes.local', 'password-1234', $this->company, ['customer.read'], 'nobody');
    }

    public function testTheStockOfAProductIsSummedOverEveryLocation(): void
    {
        $this->login('keeper@twes.local', 'password-1234');
        $site = $this->defaultLocationId();
        $this->postJson($this->path('stock-locations'), ['kind' => 'zone', 'code' => 'Z1', 'name' => 'Zone', 'parentId' => $site, 'establishmentId' => $this->establishmentId()]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $zone = $this->stringAt($this->json(), 'id');
        $this->receive($this->laptopId, $site, '10');
        $this->receive($this->laptopId, $zone, '4');
        $this->receive($this->mouseId, $site, '7');

        $this->getJson($this->path('stock-totals').'?productId[]='.$this->laptopId.'&productId[]='.$this->mouseId.'&productId[]='.$this->idleId);

        self::assertResponseIsSuccessful();
        $totals = [];
        foreach ($this->jsonList() as $row) {
            $totals[$this->stringAt($row, 'productId')] = $row['quantity'];
        }
        self::assertSame([$this->laptopId => '14.000', $this->mouseId => '7.000', $this->idleId => '0.000'], $totals, 'a product nothing moved for is on hand zero, not missing');
    }

    /**
     * stock.quarantine_on_hand: goods put aside wait for a decision, so they are not what an establishment has to sell,
     * unless the company counts them.
     */
    public function testGoodsInQuarantineAreOnHandOnlyWhereTheCompanyCountsThem(): void
    {
        $this->login('keeper@twes.local', 'password-1234');
        $site = $this->defaultLocationId();
        $this->receive($this->laptopId, $site, '10');
        $this->postJson($this->path('stock-locations'), ['kind' => 'quarantine', 'code' => 'QRT', 'name' => 'Quarantaine', 'parentId' => $site, 'establishmentId' => $this->establishmentId()]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->receive($this->laptopId, $this->stringAt($this->json(), 'id'), '4');

        $this->getJson($this->path('stock-totals').'?productId[]='.$this->laptopId);
        self::assertSame(['10.000'], array_column($this->jsonList(), 'quantity'));

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), 'stock.quarantine_on_hand', 'counted', self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->path('stock-totals').'?productId[]='.$this->laptopId);
        self::assertSame(['14.000'], array_column($this->jsonList(), 'quantity'));
    }

    public function testItNeedsTheStockRightAndLeavesOutWhatIsNotAnId(): void
    {
        $this->login('nobody@twes.local', 'password-1234');
        $this->getJson($this->path('stock-totals').'?productId[]='.$this->laptopId);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->login('keeper@twes.local', 'password-1234');
        $this->getJson($this->path('stock-totals').'?productId[]=nope');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'a value that is no id names no product');
    }

    /** The products a question names are held to what one question may name: up to it all answered, more refused with it. */
    public function testOneQuestionNamesAsManyProductsAsAnyLookupMay(): void
    {
        $most = static::getContainer()->getParameter('app.list_limits')[ListLimits::LOOKUP_IDS];
        $ids = static fn (int $count): string => implode('&', \array_map(static fn (): string => 'productId[]='.Uuid::v7()->toRfc4122(), range(1, $count)));
        $this->login('keeper@twes.local', 'password-1234');

        $this->getJson($this->path('stock-totals').'?'.$ids($most));
        self::assertResponseIsSuccessful();
        self::assertCount($most, $this->jsonList());

        $this->getJson($this->path('stock-totals').'?'.$ids($most + 1));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'productId', 'reason' => 'selection_count', 'params' => ['max' => $most]]], $this->refusals());
    }

    /**
     * Audit 2026-10-06, D-5 / G-15: another company's real product, with stock of its own, reads here exactly as an id
     * that exists nowhere: every id asked is answered, at zero when this company moved nothing for it, and their stock is
     * never summed in.
     */
    public function testAnotherCompanysProductReadsAsAnUnknownOneWithNoneOfItsStock(): void
    {
        $acme = $this->company;
        $this->company = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $theirs = Product::create($this->company, 'ART-001', new ProductDetails('Leur portable', null, ProductKind::Goods, '10'), $piece, null, [], self::heldNow());
        $this->em()->persist($theirs);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        $this->createUser('globex@twes.local', 'password-1234', $this->company, ['stock.read', 'stock.write'], 'keeper');
        $this->login('globex@twes.local', 'password-1234');
        $this->receive($theirs->getId()->toRfc4122(), $this->defaultLocationId(), '9');
        $this->company = $acme;

        $this->login('keeper@twes.local', 'password-1234');
        $absent = '0192c3a4-0000-7000-8000-000000000000';
        $this->getJson($this->path('stock-totals').'?productId[]='.$theirs->getId()->toRfc4122().'&productId[]='.$absent);

        self::assertResponseIsSuccessful();
        $totals = [];
        foreach ($this->jsonList() as $row) {
            $totals[$this->stringAt($row, 'productId')] = $row['quantity'];
        }
        self::assertSame([$theirs->getId()->toRfc4122() => '0.000', $absent => '0.000'], $totals);
    }

    private function receive(string $productId, string $locationId, string $quantity): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $productId, 'locationId' => $locationId, 'quantity' => $quantity]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function defaultLocationId(): string
    {
        $this->getJson($this->path('stock-locations'));

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function establishmentId(): string
    {
        return static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }
}
