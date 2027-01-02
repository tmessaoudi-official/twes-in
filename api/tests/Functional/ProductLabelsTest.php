<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Products\Application\CustomerPrice;
use App\Module\Products\Application\ProductLabels;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The labels of the products a person selected, read in one request: each product asked for once, in the order asked,
 * with its codes and what a customer pays for what each code enters, taxes included, as a scan of that code says it.
 * A product this company does not hold is simply not answered, which the sheet names as not found.
 */
final class ProductLabelsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testEachProductAskedComesOnceInTheOrderAskedWithWhatEachOfItsCodesCosts(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $laptop = $this->aProductWith('ART-001', 'Portable', [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1], ['role' => 'pack', 'code' => '13017620422000', 'quantity' => 12]], '100', ['FODEC', 'TVA19']);
        $cable = $this->aProductWith('ART-002', 'Câble', [], '10');

        $this->getJson($this->path([$cable, $laptop, Uuid::v7()->toRfc4122(), $laptop, 'nope']));

        self::assertResponseIsSuccessful();
        self::assertSame([
            // Loose goods with no code of their own: the label carries the reference, which a scan finds (row 102).
            ['productId' => $cable, 'reference' => 'ART-002', 'name' => 'Câble', 'codes' => [
                ['code' => 'ART-002', 'role' => 'unit', 'quantity' => 1, 'priceGross' => '10.000'],
            ]],
            ['productId' => $laptop, 'reference' => 'ART-001', 'name' => 'Portable', 'codes' => [
                ['code' => '3017620422003', 'role' => 'unit', 'quantity' => 1, 'priceGross' => '120.190'],
                ['code' => '13017620422000', 'role' => 'pack', 'quantity' => 12, 'priceGross' => '1442.280'],
            ]],
        ], $this->jsonList());
    }

    /** A pack whose price no document could total has none to print; the other codes and products keep theirs. */
    public function testACodeWhosePriceCannotBeTotalledIsAnsweredWithNone(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $dear = $this->aProductWith('ART-001', 'Portable', [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1], ['role' => 'pack', 'code' => '13017620422000', 'quantity' => 1000000]], '100000');
        $cable = $this->aProductWith('ART-002', 'Câble', [], '10');

        $this->getJson($this->path([$dear, $cable]));

        self::assertResponseIsSuccessful();
        self::assertSame([['100000.000', null], ['10.000']], \array_map(fn (array $row): array => array_column($this->arrayAt($row, 'codes'), 'priceGross'), $this->jsonList()));
    }

    /** A supplier's code says who the product is bought from: only a reader of costs is given it, here as on the product. */
    public function testASuppliersCodeIsGivenToAReaderOfCostsAlone(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $vendor = Vendor::create($this->em()->find(Company::class, $this->company->getId()) ?? $this->company, 'F-001', new VendorProfile('Sotumag'), self::heldNow());
        $this->em()->persist($vendor);
        $this->em()->flush();
        $supplier = ['role' => 'supplier', 'code' => 'SOT-77', 'quantity' => 1, 'supplierId' => $vendor->getId()->toRfc4122()];
        $coded = $this->aProductWith('ART-001', 'Portable', [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1], $supplier], '100');
        $loose = $this->aProductWith('ART-002', 'Câble', [[...$supplier, 'code' => 'SOT-78']], '10');

        $this->getJson($this->path([$coded, $loose]));
        self::assertSame([['3017620422003', 'SOT-77'], ['SOT-78', 'ART-002']], $this->codesByProduct());

        $this->createUser('counter@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['product.read'], 'counter');
        $this->login('counter@twes.local', 'password-1234');
        $this->getJson($this->path([$coded, $loose]));
        self::assertSame([['3017620422003'], ['ART-002']], $this->codesByProduct());
        self::assertStringNotContainsString('SOT-', (string) $this->client->getResponse()->getContent());
    }

    /** @return list<list<string>> each product's codes, in the order answered */
    private function codesByProduct(): array
    {
        self::assertResponseIsSuccessful();

        return \array_map(function (array $row): array {
            $codes = [];
            foreach ($this->arrayAt($row, 'codes') as $code) {
                self::assertIsArray($code);
                $codes[] = \is_string($code['code'] ?? null) ? $code['code'] : self::fail('A label\'s code is text.');
            }

            return $codes;
        }, $this->jsonList());
    }

    public function testAnotherCompanysProductIsNotAnswered(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $mine = $this->aProductWith('ART-001', 'Portable', [], '10');
        $other = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $this->createUser('globex@twes.local', 'password-1234', $other, ['product.read', 'product.write'], 'clerk');
        $this->login('globex@twes.local', 'password-1234');
        $theirs = $this->aProductWith('ART-009', 'Leur portable', [], '10', [], $other);
        $this->login('clerk@twes.local', 'password-1234');

        $this->getJson($this->path([$theirs, $mine]));

        self::assertSame([$mine], \array_map(fn (array $row): string => $this->stringAt($row, 'productId'), $this->jsonList()));
    }

    public function testNoProductsOrMoreThanTheOperatorsSelectionAreRefused(): void
    {
        $this->signedIn(['product.read']);

        $this->getJson($this->path([]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->getJson($this->path(\array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(1, $this->selectionMost() + 1))));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->getJson($this->path(\array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(1, $this->selectionMost()))));
        self::assertResponseIsSuccessful();
    }

    public function testTheReadItselfTakesOneToASelectionOfProducts(): void
    {
        $labels = static::getContainer()->get(ProductLabels::class);
        $most = $this->selectionMost();
        $ids = static fn (int $count): array => \array_map(static fn (): Uuid => Uuid::v7(), range(1, $count));
        foreach ([[], $ids($most + 1)] as $asked) {
            try {
                $labels->of($this->company, $asked, true);
                self::fail(\sprintf('%d products were read.', \count($asked)));
            } catch (\InvalidArgumentException $refused) {
                self::assertSame(\sprintf('A sheet of labels takes 1 to %d products.', $most), $refused->getMessage());
            }
        }
        // The operator's limit decides, not a list page's size.
        $wider = new ProductLabels(static::getContainer()->get(ProductRepository::class), static::getContainer()->get(CustomerPrice::class), new ParameterListLimits([ListLimits::SELECTION => 120]));
        self::assertSame([], $wider->of($this->company, $ids(101), true));
        // An id named twice counts once.
        $twice = $ids($most);
        self::assertSame([], $labels->of($this->company, [...$twice, $twice[0]], true));
    }

    public function testSomebodyWhoCannotReadProductsIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path([Uuid::v7()->toRfc4122()]));

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param list<array<string, mixed>> $codes
     * @param list<string>               $taxCodes the company's line taxes the product starts its lines with
     */
    private function aProductWith(string $reference, string $name, array $codes, string $price, array $taxCodes = [], ?Company $company = null): string
    {
        $company ??= $this->company;
        $taxes = static::getContainer()->get(TaxComponentRepository::class);
        $taxIds = \array_map(static function (string $code) use ($taxes, $company): string {
            $tax = $taxes->ofCodeInCompany($code, $company->getId());
            self::assertNotNull($tax);

            return $tax->getId()->toRfc4122();
        }, $taxCodes);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $base = '/api/companies/'.$company->getId()->toRfc4122().'/products';
        $this->postJson($base, [
            'reference' => $reference, 'name' => $name, 'description' => null, 'kind' => 'goods',
            'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => $price, 'costPrice' => null, 'categoryId' => null,
            'defaultTaxComponentIds' => $taxIds, 'customFields' => [], 'isActive' => true,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ([] !== $codes) {
            $this->sendJson('PUT', "$base/$id/barcodes", ['version' => $this->storedVersion('product', $id), 'barcodes' => $codes]);
            self::assertResponseIsSuccessful();
        }

        return $id;
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, $permissions, 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    /** More products than one selection holds is refused on the selection, with the operator's limit. */
    public function testMoreProductsThanASelectionHoldsIsRefusedWithItsLimit(): void
    {
        $this->signedIn(['product.read']);
        $most = $this->selectionMost();

        $this->getJson($this->path(\array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(0, $most))));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'productId', 'reason' => 'selection_count', 'params' => ['max' => $most]]], $this->refusals());
    }

    private function selectionMost(): int
    {
        return static::getContainer()->getParameter('app.list_limits')[ListLimits::SELECTION];
    }

    /** @param list<string> $ids */
    private function path(array $ids): string
    {
        $query = implode('&', \array_map(static fn (string $id): string => 'productId[]='.rawurlencode($id), $ids));

        return '/api/companies/'.$this->company->getId()->toRfc4122().'/product-labels'.('' === $query ? '' : '?'.$query);
    }
}
