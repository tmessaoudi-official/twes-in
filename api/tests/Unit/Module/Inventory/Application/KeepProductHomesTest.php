<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Application;

use App\Fiscal\Domain\Model\Unit;
use App\Module\Inventory\Application\KeepProductHomes;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\ProductsHeld;
use App\Module\Inventory\Domain\Model\ProductHomeLocation;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryProductHomeLocations;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemoryStockLocations;
use App\Tests\Support\InMemoryStockMovements;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class KeepProductHomesTest extends TestCase
{
    /**
     * Two people name a place for one product at once: the second waits on the product's row, and by the time it holds it
     * the first's place is a home, which stays one behind the second's rather than being dropped unsaid.
     */
    public function testAPlaceNamedWhileThisOneWaitedForTheProductStaysAHome(): void
    {
        $clock = new MockClock('2026-12-21 09:00:00');
        $now = $clock->now();
        $transactions = new FakeTransactions();
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        $main = Establishment::create($company, '000', 'Siège', true, $now);
        $establishments = new InMemoryEstablishments();
        $establishments->save($main);
        $locations = new InMemoryStockLocations();
        $manage = new ManageStockLocations($locations, new InMemoryStockMovements(), $establishments, new InMemoryAuditTrail($transactions), $clock, $transactions, new InMemoryRecordVersions());
        $site = $manage->defaultOf($main);
        [$first, $second] = \array_map(static fn (string $code) => $manage->create($company, $main->getId(), $site->getId(), StockLocationKind::Rack, $code, 'Rayon '.$code, null), ['R1', 'R2']);
        $products = new InMemoryProducts();
        $product = Product::create($company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '1250'), Unit::create($company, 'C62', 'Pièce', 0, 1, $now), null, [], $now);
        $products->save($product);
        $homes = new InMemoryProductHomeLocations();
        $held = new class(static fn () => $homes->save(ProductHomeLocation::at($product, $first, 0, $now)), $product) implements ProductsHeld {
            private bool $waited = false;

            public function __construct(private readonly \Closure $other, private readonly Product $product)
            {
            }

            public function held(Company $company, Uuid $productId, ?int $version): Product
            {
                if (!$this->waited) {
                    $this->waited = true;
                    ($this->other)();
                }

                return $this->product;
            }

            public function changedBeside(Product $product): void
            {
            }
        };

        new KeepProductHomes($homes, $locations, $products, $held, new InMemoryAuditTrail($transactions), $clock, $transactions)->set($company, $product->getId(), $second->getId(), null);

        self::assertSame(['R2', 'R1'], \array_map(static fn (ProductHomeLocation $home): string => $home->getLocation()->getCode(), $homes->ofProduct($product->getId(), $company->getId())));
    }
}
