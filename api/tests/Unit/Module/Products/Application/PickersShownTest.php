<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Products\Application;

use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Customers\Application\PickCustomers;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Products\Application\CustomerPrice;
use App\Module\Products\Application\CustomerScreenPrices;
use App\Module\Products\Application\CustomerScreenProducts;
use App\Module\Products\Application\PickProducts;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Infrastructure\Purchases\ProductsForOrders;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Module\Vendors\Infrastructure\Products\VendorsForProducts;
use App\Module\Vendors\Infrastructure\Purchases\VendorsForOrders;
use App\ModuleRegistry\Application\ModuleCatalog;
use App\ModuleRegistry\Application\ModuleStates;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\InMemoryCustomers;
use App\Tests\Support\InMemoryModuleStates;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryVendors;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every picker shows what the operator's `app.pickers.shown` says, below the twenty it shipped with or above it: one
 * canon for the product, customer and vendor pickers of every form and of the orders and products modules' own.
 */
final class PickersShownTest extends TestCase
{
    private const int MATCHING = 30;

    /** @return iterable<string, array{int}> */
    public static function shown(): iterable
    {
        yield 'fewer than the twenty shipped' => [7];
        yield 'more than the twenty shipped' => [25];
    }

    #[DataProvider('shown')]
    public function testTheProductPickerShowsWhatTheOperatorSays(int $shown): void
    {
        [$company, $products] = $this->products();
        $photos = self::createStub(ProductPhotoRepository::class);
        $photos->method('mainPhotoIdsOf')->willReturn([]);

        self::assertCount($shown, new PickProducts($products, $photos, $shown)->matching($company, 'Article'));
    }

    #[DataProvider('shown')]
    public function testTheOrdersProductPickerShowsWhatTheOperatorSays(int $shown): void
    {
        [$company, $products] = $this->products();
        $photos = self::createStub(ProductPhotoRepository::class);

        self::assertCount($shown, new ProductsForOrders($products, new PickProducts($products, $photos, 20), $shown)->matching($company, 'Article'));
    }

    /** The customer screen lists what the operator's `app.customer_screen.shown` says, fewer or more than its eight. */
    #[DataProvider('screen')]
    public function testTheCustomerScreenListsWhatTheOperatorSays(int $shown): void
    {
        [$company, $products] = $this->products();
        $photos = self::createStub(ProductPhotoRepository::class);
        $photos->method('mainPhotoIdsOf')->willReturn([]);
        $prices = new CustomerPrice(new InMemoryTaxComponents(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales(), new ExcludedTaxFamilies(ShippedFiscalPresets::presets()));

        $starting = self::createStub(CustomerScreenPrices::class);
        $starting->method('startingPrice')->willReturnCallback(static fn (Product $product): string => $product->getDetails()->unitPriceNet);

        self::assertCount($shown, new CustomerScreenProducts($products, $prices, $starting, $photos, $shown)->matching($company, 'Article'));
    }

    /** @return iterable<string, array{int}> */
    public static function screen(): iterable
    {
        yield 'fewer than the eight shipped' => [3];
        yield 'more than the eight shipped' => [12];
    }

    #[DataProvider('shown')]
    public function testTheCustomerPickerShowsWhatTheOperatorSays(int $shown): void
    {
        $company = self::company();
        $customers = new InMemoryCustomers();
        $now = new \DateTimeImmutable('2026-12-11');
        for ($n = 1; $n <= self::MATCHING; ++$n) {
            $customers->save(Customer::create($company, \sprintf('CLI-%04d', $n), new CustomerProfile(CustomerKind::Company, 'Client '.$n), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now));
        }
        $pick = new PickCustomers($customers, new ExcludedTaxFamilies(ShippedFiscalPresets::presets()), ShippedFiscalPresets::presets(), $shown);

        self::assertCount($shown, $pick->matching($company, 'Client'));
    }

    #[DataProvider('shown')]
    public function testTheVendorPickersOfOrdersAndProductsShowWhatTheOperatorSays(int $shown): void
    {
        [$company, $vendors] = $this->vendors();

        self::assertCount($shown, new VendorsForOrders($vendors, $shown)->matching($company, 'Fournisseur'), 'an order\'s vendor');
        self::assertCount($shown, new VendorsForProducts($vendors, new ModuleStates(new ModuleCatalog([]), new InMemoryModuleStates()), $shown)->matching($company, 'Fournisseur'), 'a product\'s vendor');
    }

    private static function company(): Company
    {
        return new Company('Atelier', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
    }

    /** @return array{Company, InMemoryProducts} */
    private function products(): array
    {
        $company = self::company();
        $products = new InMemoryProducts();
        $now = new \DateTimeImmutable('2026-12-11');
        $unit = Unit::create($company, 'C62', 'pièce', 0, 1, $now);
        for ($n = 1; $n <= self::MATCHING; ++$n) {
            $products->save(Product::create($company, \sprintf('ART-%04d', $n), new ProductDetails('Article '.$n, null, ProductKind::Goods, '10'), $unit, null, [], $now));
        }

        return [$company, $products];
    }

    /** @return array{Company, InMemoryVendors} */
    private function vendors(): array
    {
        $company = self::company();
        $vendors = new InMemoryVendors();
        $now = new \DateTimeImmutable('2026-12-11');
        for ($n = 1; $n <= self::MATCHING; ++$n) {
            $vendors->save(Vendor::create($company, \sprintf('FRN-%04d', $n), new VendorProfile('Fournisseur '.$n), $now));
        }

        return [$company, $vendors];
    }
}
