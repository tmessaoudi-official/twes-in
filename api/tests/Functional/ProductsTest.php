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
use App\Module\Products\Application\ChangeProductCost;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\CostChangeSource;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class ProductsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testTheOptionsSayWhatTheProductFormAsksFor(): void
    {
        $this->signedIn(['product.read']);

        $this->getJson($this->companyPath().'/product-options');

        self::assertResponseIsSuccessful();
        $options = $this->json();
        self::assertSame(['TND', 3], [$options['currency'], $options['currencyScale']]);
        $units = $this->arrayAt($options, 'units');
        self::assertContains('C62', array_column($units, 'code'));
        $first = $units[0];
        self::assertIsArray($first);
        self::assertSame(['id', 'code', 'name', 'decimals'], array_keys($first));
        $codes = array_column($this->arrayAt($options, 'taxes'), 'code');
        self::assertContains('TVA19', $codes);
        self::assertContains('FODEC', $codes);
        self::assertNotContains('TIMBRE', $codes, 'a stamp is charged on the document');
        self::assertNotContains('RS1', $codes, 'a withholding is charged on the document');
        // The preset's default rate is what a new product starts from, as a line naming no product already does.
        $taxes = $this->arrayAt($options, 'taxes');
        self::assertIsArray($taxes[0]);
        self::assertSame(['id', 'code', 'name', 'family', 'isDefault'], array_keys($taxes[0]));
        self::assertSame(['TVA19'], array_column(array_filter($taxes, static fn (mixed $tax): bool => \is_array($tax) && true === $tax['isDefault']), 'code'));
    }

    public function testAWriterAddsAProductWithItsCategoryAndLineTaxes(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->companyPath().'/product-categories', ['name' => 'Matériel']);
        $categoryId = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path(), $this->product(['categoryId' => $categoryId, 'defaultTaxComponentIds' => [$this->taxId('FODEC'), $this->taxId('TVA19')], 'unitPriceNet' => '1250.5']));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $this->json();
        self::assertSame('ART-001', $created['reference']);
        self::assertSame('goods', $created['kind']);
        self::assertSame('1250.5000', $created['unitPriceNet']);
        self::assertNull($created['costPrice']);
        self::assertSame($this->unitId('C62'), $created['unitId']);
        self::assertSame($categoryId, $created['categoryId']);
        self::assertSame([$this->taxId('FODEC'), $this->taxId('TVA19')], $created['defaultTaxComponentIds']);
        self::assertSame([], $created['barcodes']);
        self::assertTrue($created['isActive']);

        $this->getJson($this->path($this->stringAt($created, 'id')));
        self::assertResponseIsSuccessful();
        self::assertSame('1250.5000', $this->json()['unitPriceNet'], 'the database keeps four decimals too');
        $this->getJson($this->path());
        self::assertCount(1, $this->jsonList());
        self::assertSame('[]', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'product.created'"));
        $this->getJson($this->companyPath().'/product-categories');
        self::assertSame([1], array_column($this->jsonList(), 'productCount'));
    }

    /** Its unit switched off since is in no list of units: the product names it itself, and is still saved with it. */
    public function testAProductNamesItsUnitOnceItIsSwitchedOffAndIsStillRevised(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');
        $name = $this->stringAt($this->json(), 'unitName');
        $unit = $this->unitId('C62');
        $this->em()->getConnection()->executeStatement('UPDATE unit SET is_active = false WHERE id = ?', [$unit]);

        $this->getJson($this->companyPath().'/product-options');
        self::assertNotContains($unit, array_column($this->arrayAt($this->json(), 'units'), 'id'));
        $this->getJson($this->path($id));
        self::assertSame([$unit, $name], [$this->json()['unitId'] ?? null, $this->json()['unitName'] ?? null]);
        self::assertNotSame('', $name);
        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitPriceNet' => '1300']));
        self::assertResponseIsSuccessful();
        self::assertSame([$unit, '1300.0000'], [$this->json()['unitId'] ?? null, $this->json()['unitPriceNet'] ?? null]);
    }

    /** A tax switched off since stays on the product that holds it: the options name it apart, or its form could not show it. */
    public function testTheOptionsNameApartTheLineTaxesSwitchedOffSinceWhichAProductHoldingThemKeeps(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $tax = $this->taxId('TVA19');
        $this->postJson($this->path(), $this->product(['defaultTaxComponentIds' => [$tax]]));
        $id = $this->stringAt($this->json(), 'id');
        $this->getJson($this->companyPath().'/product-options');
        self::assertSame([], $this->json()['retiredTaxes'] ?? null);
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET is_active = false WHERE company_id = :company AND code IN ('TVA19', 'TIMBRE')", ['company' => $this->company->getId()->toRfc4122()]);

        $this->getJson($this->companyPath().'/product-options');
        $options = $this->json();
        self::assertNotContains('TVA19', array_column($this->arrayAt($options, 'taxes'), 'code'));
        self::assertSame(['TVA19'], array_column($this->arrayAt($options, 'retiredTaxes'), 'code'), 'a stamp is no product’s, switched off or not');
        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitPriceNet' => '1300', 'defaultTaxComponentIds' => [$tax]]));
        self::assertResponseIsSuccessful();
        self::assertSame([$tax], $this->json()['defaultTaxComponentIds'] ?? null);
    }

    /**
     * The list's prix TTC, marge and marge % (row 55, ruled 2026-10-21): the price taxes included counted by the
     * invoices' calculator, the margin over the cost and as a percentage of the price, the margin only to whoever may
     * read costs, as it tells the cost.
     */
    public function testAProductSaysItsPriceTaxesIncludedAndItsMarginToACostReader(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->postJson($this->path(), $this->product(['defaultTaxComponentIds' => [$this->taxId('TVA19')], 'costPrice' => '1000']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path(), $this->product(['reference' => 'ART-002', 'unitPriceNet' => '0', 'costPrice' => '12.5']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path(), $this->product(['reference' => 'ART-003']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        $figures = static fn (array $row): array => [$row['reference'] ?? null, $row['unitPriceGross'] ?? null, $row['margin'] ?? null, $row['marginPercent'] ?? null, $row['markupPercent'] ?? null];
        self::assertSame([
            ['ART-001', '1487.500', '250.0000', '20.0', '25.0'],
            ['ART-002', '0.000', '-12.5000', null, '-100.0'],
            ['ART-003', '1250.000', null, null, null],
        ], \array_map($figures, $this->jsonList()), 'a price of nothing leaves no share of the price, a cost of nothing no margin; the markup is a share of the cost');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->createUser('clerk@twes.local', 'password-1234', $company, ['product.read'], 'counter');
        $this->login('clerk@twes.local', 'password-1234');
        $this->getJson($this->path());
        self::assertSame([
            ['ART-001', '1487.500', null, null, null],
            ['ART-002', '0.000', null, null, null],
            ['ART-003', '1250.000', null, null, null],
        ], \array_map($figures, $this->jsonList()), 'a margin tells the cost');
    }

    public function testWhatTheCompanyOrTheShapeRefusesAnswersUnprocessableNamingTheField(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $absent = '0192c3a4-0000-7000-8000-000000000000';

        foreach ([
            'reference' => ['reference' => 'ART 001'],
            'name' => ['name' => ''],
            'kind' => ['kind' => 'robot'],
            'unitPriceNet' => ['unitPriceNet' => '12,5'],
            'costPrice' => ['costPrice' => '-3'],
            'unitId' => ['unitId' => $absent],
            'categoryId' => ['categoryId' => $absent],
            'defaultTaxComponentIds' => ['defaultTaxComponentIds' => [$this->taxId('TIMBRE')]],
        ] as $field => $change) {
            $this->postJson($this->path(), $this->product($change));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field, (string) $this->client->getResponse()->getContent());
        }

        $this->postJson($this->path(), $this->product(['defaultTaxComponentIds' => ['first' => $this->taxId('TVA19')]]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the default taxes are a list, never a map');
        $this->getJson($this->path());
        self::assertSame([], $this->jsonList());
    }

    /** The form's rules and the domain's answer one shape, under the reasons a product file is refused with. */
    public function testARefusalNamesItsFieldAndAReasonTheScreenTranslates(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $absent = '0192c3a4-0000-7000-8000-000000000000';

        foreach ([
            'reference' => [['reference' => 'ART 001'], 'invalid_reference', ['max' => 32]],
            'name' => [['name' => ''], 'value_required', []],
            'description' => [['description' => str_repeat('a', ProductDetails::DESCRIPTION_MAX + 1)], 'invalid_text', ['max' => ProductDetails::DESCRIPTION_MAX]],
            'substitutionGroup' => [['substitutionGroup' => str_repeat('a', ProductDetails::GROUP_MAX + 1)], 'invalid_text', ['max' => ProductDetails::GROUP_MAX]],
            'kind' => [['kind' => 'robot'], 'unknown_choice', []],
            'tracking' => [['kind' => 'service', 'tracking' => 'lot'], 'service_untracked', []],
            'unitPriceNet' => [['unitPriceNet' => '12,5'], 'invalid_price', []],
            'costPrice' => [['costPrice' => '-3'], 'invalid_price', []],
            'unitId' => [['unitId' => $absent], 'unknown_choice', []],
            'categoryId' => [['categoryId' => $absent], 'unknown_choice', []],
            'defaultTaxComponentIds' => [['defaultTaxComponentIds' => [$this->taxId('TIMBRE')]], 'tax_on_document', ['tax' => 'Droit de timbre']],
        ] as $field => [$change, $reason, $params]) {
            $this->postJson($this->path(), $this->product($change));

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame([['propertyPath' => $field, 'reason' => $reason, 'params' => $params]], $this->refusals(), $field);
        }

        // A revision refuses in the same shape.
        $id = $this->created($this->product());
        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitId' => $absent]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'unitId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());
    }

    /** A product left without a reference is given the next free one of its company's format (docs/SPEC.md § 7, 2026-09-17 (3)). */
    public function testANewProductLeftWithoutAReferenceIsGivenTheOneThePreviewSaid(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertResponseIsSuccessful();
        self::assertSame('ART-00001', $this->json()['reference']);
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00001', $this->json()['reference'], 'reading it takes nothing');

        $this->postJson($this->path(), $this->product(['reference' => '']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('ART-00001', $this->json()['reference']);
        $createdId = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path(), $this->product(['reference' => 'ART-00002', 'name' => 'Typed']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00003', $this->json()['reference'], 'a reference a product holds is stepped over');
        $this->postJson($this->path(), $this->product(['reference' => '', 'name' => 'Third']));
        self::assertSame('ART-00003', $this->json()['reference']);

        $this->sendJson('PUT', $this->path($createdId), $this->product(['version' => 1, 'reference' => '']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a product keeps a reference');
        self::assertStringContainsString('reference', (string) $this->client->getResponse()->getContent());
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00004', $this->json()['reference']);
    }

    public function testTheCompanyAndEachCategoryWriteTheReferenceTheirOwnWay(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write', 'company.settings']);
        $this->postJson($this->companyPath().'/product-categories', ['name' => 'Boulonnerie']);
        $categoryId = $this->stringAt($this->json(), 'id');
        $settings = $this->companyPath().'/settings/article.reference_format';

        $this->sendJson('PUT', $settings, ['level' => 'company', 'value' => 'REF/{SEQ:3}']);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $settings, ['level' => 'product_category', 'productCategoryId' => $categoryId, 'value' => 'BOI-{SEQ:4}']);
        self::assertResponseIsSuccessful();
        foreach (['REF {SEQ}', 'REF-', '{SEQ}-{SEQ}', '-{SEQ}', 'ABCDEFGHIJKLMNOP{SEQ}'] as $refused) {
            $this->sendJson('PUT', $settings, ['level' => 'company', 'value' => $refused]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }

        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('REF/001', $this->json()['reference']);
        $this->getJson($this->companyPath().'/product-reference-preview?categoryId='.$categoryId);
        self::assertSame('BOI-0001', $this->json()['reference']);

        $this->postJson($this->path(), $this->product(['reference' => '', 'categoryId' => $categoryId]));
        self::assertSame('BOI-0001', $this->json()['reference']);
        $this->postJson($this->path(), $this->product(['reference' => '', 'name' => 'Sans catégorie']));
        self::assertSame('REF/002', $this->json()['reference'], 'one counter for the company, whichever format writes it');
    }

    /**
     * A company may take the number when the form opens rather than when it is saved, so the reference shown is the one
     * kept (A11): the reservation takes it at once, says it again in another category without taking another, and moves
     * on only when a product already holds what it would write.
     */
    public function testACompanyMayReserveTheReferenceWhenTheFormOpens(): void
    {
        $this->signedIn(['company.read', 'product.read', 'product.write', 'company.settings']);
        $this->postJson($this->companyPath().'/product-categories', ['name' => 'Boulonnerie']);
        $categoryId = $this->stringAt($this->json(), 'id');
        $this->sendJson('PUT', $this->companyPath().'/settings/article.reference_format', ['level' => 'product_category', 'productCategoryId' => $categoryId, 'value' => 'BOI-{SEQ:4}']);
        self::assertResponseIsSuccessful();

        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertFalse($this->json()['reservedOnOpen'], 'taken at the save by default');
        $this->sendJson('PUT', $this->companyPath().'/settings/article.reference_reserved_on_open', ['level' => 'company', 'value' => true]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertTrue($this->json()['reservedOnOpen']);

        $reservations = $this->companyPath().'/product-reference-reservations';
        $this->postJson($reservations, []);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['ART-00001', 1], [$this->json()['reference'], $this->json()['number']]);
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00002', $this->json()['reference'], 'the number is taken');

        $this->postJson($reservations, ['categoryId' => $categoryId, 'number' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('BOI-0001', $this->json()['reference'], 'the number reserved, written the category\'s way');
        self::assertSame(1, $this->json()['number']);
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00002', $this->json()['reference'], 'saying it again takes nothing');

        $this->postJson($this->path(), $this->product(['reference' => 'BOI-0001', 'categoryId' => $categoryId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('BOI-0001', $this->json()['reference'], 'the reference shown is the one kept');

        $this->postJson($reservations, ['categoryId' => $categoryId, 'number' => 1]);
        self::assertSame(['BOI-0002', 2], [$this->json()['reference'], $this->json()['number']], 'a product holds it: the next free one is taken');
        $this->postJson($reservations, ['number' => 7]);
        self::assertSame(['ART-00003', 3], [$this->json()['reference'], $this->json()['number']], 'a number never taken is not handed out');

        $this->postJson($reservations, ['number' => 0]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAReservationIsForAWriterOfThisCompany(): void
    {
        $other = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $theirs = ProductCategory::create($other, 'Matériel', null, self::heldNow());
        $this->em()->persist($theirs);
        $this->em()->flush();
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['product.read', 'product.write'], 'writer');
        $this->signedIn(['product.read']);

        $this->postJson($this->companyPath().'/product-reference-reservations', []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a reader adds no product');

        $this->login('writer@twes.local', 'password-1234');
        $this->postJson('/api/companies/'.$other->getId()->toRfc4122().'/product-reference-reservations', []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->companyPath().'/product-reference-reservations', ['categoryId' => $theirs->getId()->toRfc4122()]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('categoryId', (string) $this->client->getResponse()->getContent());
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertSame('ART-00001', $this->json()['reference'], 'a refused reservation takes nothing');
    }

    public function testThePreviewIsForAWriterOfThisCompanyWithProductsOn(): void
    {
        $other = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $theirs = ProductCategory::create($other, 'Matériel', null, self::heldNow());
        $this->em()->persist($theirs);
        $this->em()->flush();
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['product.read', 'product.write'], 'writer');
        $this->signedIn(['product.read']);

        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a reader adds no product, and is answered as a stranger');

        $this->login('writer@twes.local', 'password-1234');
        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/product-reference-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/product-reference-preview?categoryId='.$theirs->getId()->toRfc4122());
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('categoryId', (string) $this->client->getResponse()->getContent());

        $this->em()->persist(ModuleState::of($this->em()->find(Company::class, $this->company->getId()) ?? self::fail('Acme is gone.'), 'products', false, self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->companyPath().'/product-reference-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'products switched off');
    }

    /** A reference another product has is refused on the reference, where the form says it, on a creation and a revision alike. */
    public function testAReferenceAnotherProductHasAnswersConflictOnTheReference(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());

        $this->postJson($this->path(), $this->product(['name' => 'Autre']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'reference', 'reason' => 'reference_taken', 'params' => []]], $this->refusals());

        $this->postJson($this->path(), $this->product(['reference' => 'ART-002', 'name' => 'Autre']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $other = $this->stringAt($this->json(), 'id');
        $this->sendJson('PUT', $this->path($other), $this->product(['version' => 1, 'name' => 'Autre']));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'reference', 'reason' => 'reference_taken', 'params' => []]], $this->refusals());
    }

    /**
     * A product's codes are written as one list, on their own (docs/SPEC.md § 7, 2026-09-22 11:05): the product's
     * PUT never touches them, so the product form cannot wipe codes it does not show.
     */
    public function testAProductsCodesAreWrittenAsOneListAndThePlainRevisionKeepsThem(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['version' => $this->storedVersion('product', $id), 'barcodes' => [['role' => 'pack', 'code' => '13017620422000', 'quantity' => 12], ['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1]]]);

        self::assertResponseIsSuccessful();
        $codes = [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1, 'supplierId' => null], ['role' => 'pack', 'code' => '13017620422000', 'quantity' => 12, 'supplierId' => null]];
        self::assertSame($codes, $this->json()['barcodes']);
        self::assertSame('{"fields": ["barcodes"]}', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'product.revised'"));

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 2, 'name' => 'Renommé', 'barcodes' => []]));
        self::assertResponseIsSuccessful();
        self::assertSame($codes, $this->json()['barcodes'], 'a revision of the product keeps its codes, whatever it sends');
        $this->getJson($this->path($id));
        self::assertSame($codes, $this->json()['barcodes']);
    }

    /**
     * The codes are written beside the product's form, so they name the product's version and move it (docs/SPEC.md
     * § 7, 2026-10-17 08:55): a list read before another person's change is refused rather than written over it, and
     * a product form open elsewhere is told.
     */
    public function testACodeListNamesTheProductVersionItWasReadAtAndMovesIt(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');
        $read = $this->intAt($this->json(), 'version');
        $unit = ['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1];

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['barcodes' => [$unit]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a list sent without the version it was read at');
        self::assertContains(['propertyPath' => 'version', 'reason' => 'value_required', 'params' => []], $this->refusals());

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['barcodes' => [$unit], 'version' => $read]);
        self::assertResponseIsSuccessful();
        $moved = $this->intAt($this->json(), 'version');
        self::assertSame($read + 1, $moved, 'the codes changed, so the product\'s version moved, and the answer says which');
        self::assertSame($moved, $this->storedVersion('product', $id));

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['barcodes' => [], 'version' => $read]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a list read before the change is refused');
        self::assertSame('/problems/record-changed', $this->stringAt($this->json(), 'type'));
        $this->getJson($this->path($id));
        self::assertSame([$unit + ['supplierId' => null]], $this->json()['barcodes'], 'and nothing of it is written');

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['barcodes' => [$unit], 'version' => $moved]);
        self::assertResponseIsSuccessful();
        self::assertSame($moved, $this->intAt($this->json(), 'version'), 'the same codes change nothing, the version neither');
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, string, array<string, int|string>}> */
    public static function refusedCodes(): iterable
    {
        $range = ['min' => 1, 'max' => 1000000];
        yield 'a space inside' => ['barcodes.0.code', [['role' => 'unit', 'code' => 'with space', 'quantity' => 1]], 'invalid_barcode', []];
        yield 'a wrong check digit' => ['barcodes.0.code', [['role' => 'unit', 'code' => '3017620422004', 'quantity' => 1]], 'invalid_barcode', []];
        yield 'a pack of one' => ['barcodes.0.quantity', [['role' => 'pack', 'code' => 'P-1', 'quantity' => 1]], 'invalid_pack_quantity', []];
        yield 'a unit code of two pieces' => ['barcodes.0.quantity', [['role' => 'unit', 'code' => 'U-1', 'quantity' => 2]], 'unit_code_one_piece', []];
        yield 'a scan of no piece' => ['barcodes[0].quantity', [['role' => 'pack', 'code' => 'P-1', 'quantity' => 0]], 'whole_number_between', $range];
        yield 'a supplier code without its supplier' => ['barcodes.0.supplierId', [['role' => 'supplier', 'code' => 'P-1', 'quantity' => 1]], 'value_required', []];
        yield 'an unknown supplier' => ['barcodes.0.supplierId', [['role' => 'supplier', 'code' => 'P-1', 'quantity' => 1, 'supplierId' => '0192c3a4-0000-7000-8000-000000000000']], 'unknown_choice', []];
        yield 'the same code twice' => ['barcodes.1.code', [['role' => 'internal', 'code' => 'X-1', 'quantity' => 1], ['role' => 'internal', 'code' => 'X-1', 'quantity' => 1]], 'barcode_twice', []];
        yield 'an unknown role' => ['barcodes[0].role', [['role' => 'pallet', 'code' => 'P-1', 'quantity' => 1]], 'not_one_of', ['choices' => 'unit, pack, supplier, internal']];
    }

    /**
     * Each refusal names its row's field and a reason the screen words (docs/SPEC.md § 7, row 57), never a bare
     * « Valeur refusée ».
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, int|string>  $params
     */
    #[DataProvider('refusedCodes')]
    public function testAMalformedCodeIsRefusedNamingItsRow(string $field, array $rows, string $reason, array $params): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['version' => $this->storedVersion('product', $id), 'barcodes' => $rows]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => $field, 'reason' => $reason, 'params' => $params]], $this->refusals());
    }

    /**
     * A code is unique within the company, every role together, so a scan finds exactly one product (docs/SPEC.md § 7,
     * 2026-09-17, 2026-09-22 11:05). The refusal names the row and the product holding the code, for the form to say.
     */
    public function testACodeAnotherProductHoldsAnswersConflictNamingItWhileKeepingItsOwnDoesNot(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $first = $this->created($this->product());
        $second = $this->created($this->product(['reference' => 'ART-002']));
        $this->sendJson('PUT', $this->path($first).'/barcodes', ['version' => $this->storedVersion('product', $first), 'barcodes' => [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1]]]);
        self::assertResponseIsSuccessful();

        // The same GTIN with a leading zero, on a pack: still the same code.
        $this->sendJson('PUT', $this->path($second).'/barcodes', ['version' => $this->storedVersion('product', $second), 'barcodes' => [['role' => 'internal', 'code' => 'X-1', 'quantity' => 1], ['role' => 'pack', 'code' => '03017620422003', 'quantity' => 6]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a second product cannot take the same code');
        self::assertStringContainsString('barcodes.1.code: 03017620422003 is already a code of ART-001', $this->stringAt($this->json(), 'detail'));
        // The holder is said as data, which the screen words; its English detail is never parsed.
        self::assertSame([['propertyPath' => 'barcodes.1.code', 'reason' => 'barcode_taken', 'params' => ['reference' => 'ART-001', 'code' => '03017620422003']]], $this->refusals());

        // Its own code is not "taken" by anyone else, and the same list again is no change: nothing more is audited.
        $this->sendJson('PUT', $this->path($first).'/barcodes', ['version' => $this->storedVersion('product', $first), 'barcodes' => [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1]]]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM audit_log WHERE action = 'product.revised'"));
    }

    /** A code spelled whole finds its product in the list and in a document's picker, first, whatever else matches. */
    public function testACodeSpelledWholeFindsItsProductFirst(): void
    {
        $this->signedIn(['product.read', 'product.write', 'invoice.read', 'invoice.write']);
        $screws = $this->created($this->product(['reference' => 'ZZZ-9', 'name' => 'Carton de vis']));
        $this->sendJson('PUT', $this->path($screws).'/barcodes', ['version' => $this->storedVersion('product', $screws), 'barcodes' => [['role' => 'pack', 'code' => '10012345678902', 'quantity' => 100]]]);
        // Its name matches the words "carton" too; the product whose code the words ARE comes first all the same.
        $this->created($this->product(['reference' => 'AAA-1', 'name' => 'Carton vide']));

        $this->getJson($this->path().'?q=10012345678902');
        self::assertSame(['ZZZ-9'], array_column($this->jsonList(), 'reference'));
        $this->getJson($this->companyPath().'/invoice-options/products?q=10012345678902');
        self::assertSame(['ZZZ-9'], array_column($this->jsonList(), 'reference'));
        $this->getJson($this->companyPath().'/invoice-options/products?q=carton');
        self::assertSame(['AAA-1', 'ZZZ-9'], array_column($this->jsonList(), 'reference'), 'words alone keep the reference order');
        // Part of a code finds nothing: a code is found whole.
        $this->getJson($this->path().'?q=1001234567');
        self::assertSame([], $this->jsonList());
        // A GS1 scan finds the product its (01) names, the lot and serial it carried being no part of the product.
        $this->getJson($this->path().'?q='.rawurlencode(']C10110012345678902'."10LOT-7\x1D".'21SN99'));
        self::assertSame(['ZZZ-9'], array_column($this->jsonList(), 'reference'));
        $this->getJson($this->companyPath().'/invoice-options/products?q='.rawurlencode('(01)10012345678902(10)B2'));
        self::assertSame(['ZZZ-9'], array_column($this->jsonList(), 'reference'));
    }

    /** @param array<string, mixed> $body */
    private function created(array $body): string
    {
        $this->postJson($this->path(), $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    public function testAPageOfTheListCostsTheSameStatementsWhateverTheRowsItHolds(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        // Each its own unit, codes and vendor, so the identity map cannot hide a read per row.
        foreach (['C62', 'H87', 'HUR', 'DAY', 'KGM', 'MTR'] as $n => $unit) {
            $vendor = Vendor::create($this->em()->find(Company::class, $this->company->getId()) ?? $this->company, 'FRN-000'.$n, new VendorProfile('Fournisseur '.$n), self::heldNow());
            $this->em()->persist($vendor);
            $this->em()->flush();
            $id = $this->created($this->product(['reference' => 'ART-10'.$n, 'unitId' => $this->unitId($unit), 'vendorIds' => [$vendor->getId()->toRfc4122()]]));
            $this->sendJson('PUT', $this->path($id).'/barcodes', ['version' => $this->storedVersion('product', $id), 'barcodes' => [['role' => 'unit', 'code' => 'CODE-'.$n, 'quantity' => 1]]]);
            self::assertResponseIsSuccessful();
        }
        $this->em()->clear();

        $statements = [1 => $this->statementsForAPageOf($this->path(), 1), 6 => $this->statementsForAPageOf($this->path(), 6)];

        self::assertSame($statements[1], $statements[6], 'six rows cost what one does (audit PF-07)');
        // Measured 12 on 2026-09-25 (17 for six rows before), the session and the company's checks included, plus one:
        // the read of whether the person ended this session (the connected devices screen), made on every signed-in request;
        // plus one: the page's main photos, read for all its rows at once; plus one: whether the company keeps stock, which
        // decides whether « à compter » may be said on the page's rows; plus one: which « À vérifier » reasons the company
        // leaves out (article.check_left_out), once a page; plus one: where the company rounds VAT, which a row's price with
        // taxes is counted under (document.vat_rounding_point), once a page; plus one: what a suggested price keeps of the
        // margin (article.price_follow_keeps), once a page.
        self::assertLessThanOrEqual(18, $statements[6]);
    }

    public function testARevisionIsAuditedWithTheNamesOfTheFieldsItChanged(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitPriceNet' => '1300', 'unitId' => $this->unitId('HUR'), 'kind' => 'service', 'isActive' => false]));

        self::assertResponseIsSuccessful();
        self::assertSame(['1300.0000', 'service', false], [$this->json()['unitPriceNet'], $this->json()['kind'], $this->json()['isActive']]);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'product.revised'");
        self::assertIsString($changes);
        self::assertSame(['fields' => ['kind', 'unitPriceNet', 'unitId', 'isActive']], json_decode($changes, true));
    }

    /**
     * A write that is not a person's form, as the cost a goods receipt brings, reads the row under a lock: one saved
     * by someone else since the product was read is waited for and read again, never refused as changed.
     */
    public function testACostFromAReceiptLandsOnAProductSavedSinceItWasRead(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');
        $product = $this->em()->find(Product::class, Uuid::fromString($id)) ?? self::fail('The product is gone.');
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('Acme is gone.');
        // Another request saves the same product after this one read it.
        $this->em()->getConnection()->executeStatement('UPDATE product SET version = version + 1, name = ? WHERE id = ?', ['Saved since', $id]);

        $changed = static::getContainer()->get(ChangeProductCost::class)->handle($company, $product, '12.5', CostChangeSource::Receipt, null, null);

        self::assertTrue($changed);
        $row = $this->em()->getConnection()->fetchAssociative('SELECT cost_price, name, version FROM product WHERE id = ?', [$id]);
        self::assertSame(['cost_price' => '12.5000', 'name' => 'Saved since', 'version' => 3], $row);
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitPriceNet' => '1300']));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'unitPriceNet' => '1400']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path($id));
        self::assertSame(['1300.0000', 2], [$this->json()['unitPriceNet'], $this->json()['version']]);
    }

    public function testAChangeOfItsCodesMovesTheVersionTheProductFormIsCheckedAgainst(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id).'/barcodes', ['version' => $this->storedVersion('product', $id), 'barcodes' => [['role' => 'unit', 'code' => '3017620422003', 'quantity' => 1]]]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path($id));
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1, 'name' => 'Renommé']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->product(['version' => 1]));

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->product(['unitPriceNet' => '1300']));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    public function testAProductsCustomFieldsAreTheCompanysFieldsForProducts(): void
    {
        $this->signedIn(['product.read', 'product.write', 'company.read', 'company.settings']);
        $this->postJson($this->companyPath().'/custom-fields', ['entity' => 'product', 'key' => 'warranty', 'label' => 'Garantie (mois)', 'type' => 'number', 'required' => true, 'choices' => [], 'sortOrder' => 0, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->companyPath().'/custom-fields', ['entity' => 'customer', 'key' => 'sector', 'label' => 'Secteur', 'type' => 'text', 'required' => false, 'choices' => [], 'sortOrder' => 0, 'isActive' => true]);

        $this->getJson($this->companyPath().'/custom-fields?entity=product');
        self::assertSame(['warranty'], array_column($this->jsonList(), 'key'));

        $this->postJson($this->path(), $this->product());
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('customFields.warranty', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->path(), $this->product(['customFields' => ['warranty' => 24, 'sector' => 'retail']]));
        self::assertStringContainsString('customFields.sector', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path(), $this->product(['customFields' => ['warranty' => 24]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['warranty' => 24], $this->json()['customFields']);
    }

    public function testAReaderOnlyReadsAndAnotherCompanysProductIsNotFound(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $globex->getId());
        self::assertNotNull($unit);
        $theirs = Product::create($globex, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '10'), $unit, null, [], self::heldNow());
        $this->em()->persist($theirs);
        $this->em()->flush();
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['product.read'], 'reader');
        $this->signedIn(['product.read', 'product.write']);
        $this->postJson($this->path(), $this->product());
        $mine = $this->stringAt($this->json(), 'id');

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($mine));
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path($mine), $this->product(['version' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path(), $this->product(['reference' => 'ART-002']));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->getJson($this->path($theirs->getId()->toRfc4122()));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/products');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('not-a-uuid'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheListIsAPageSearchedNarrowedAndSortedByTheApi(): void
    {
        $now = self::heldNow();
        $units = static::getContainer()->get(UnitRepository::class);
        $piece = $units->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        foreach (range(1, 27) as $n) {
            $this->em()->persist(Product::create($this->company, \sprintf('ART-%04d', $n), new ProductDetails('Article '.$n, null, ProductKind::Goods, '10'), $piece, null, [], $now));
        }
        $grocery = ProductCategory::create($this->company, 'Épicerie', null, $now);
        $this->em()->persist($grocery);
        $coffee = Product::create($this->company, 'ART-0100', new ProductDetails('Café moulu Carthage', null, ProductKind::Service, '12.5'), $piece, $grocery, [], $now);
        $coffee->replaceBarcodes([new BarcodeLine(BarcodeRole::Unit, new Barcode('6191234567897'), 1)], $now);
        $this->em()->persist($coffee);
        $retired = Product::create($this->company, 'ART-0101', new ProductDetails('Zitouna thé vert', null, ProductKind::Goods, '4'), $piece, null, [], $now);
        $retired->revise('ART-0101', new ProductDetails('Zitouna thé vert', null, ProductKind::Goods, '4'), $piece, null, [], false, $now);
        $this->em()->persist($retired);
        $this->em()->flush();
        $this->signedIn(['product.read']);

        $this->getJson($this->path());
        self::assertCount(25, $this->jsonList());
        self::assertSame(29, $this->jsonPage()['totalItems']);

        foreach ([
            'q=cafe' => ['ART-0100'],
            'q=CARTHAGE' => ['ART-0100'],
            // A code is found whole, never by a part of it (docs/SPEC.md § 7, 2026-09-22).
            'q=6191234567897' => ['ART-0100'],
            'q=6191234' => [],
            'q=art-0101' => ['ART-0101'],
            'q=zz' => [],
            'kind=service' => ['ART-0100'],
            'isActive=false' => ['ART-0101'],
            'order[reference]=desc&itemsPerPage=1' => ['ART-0101'],
            'order[name]=desc&itemsPerPage=1' => ['ART-0101'],
            'order[kind]=desc&itemsPerPage=1' => ['ART-0100'],
            'order[category]=asc&itemsPerPage=1' => ['ART-0100'],
            'order[category]=desc&itemsPerPage=1' => ['ART-0100'],
            'order[isActive]=asc&itemsPerPage=1' => ['ART-0101'],
        ] as $query => $references) {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertSame($references, array_column($this->jsonList(), 'reference'), $query);
        }

        $this->getJson($this->path().'?kind=robot');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testEveryFilterOfTheListCombines(): void
    {
        $now = self::heldNow();
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $tools = ProductCategory::create($this->company, 'Outillage', null, $now);
        $drills = ProductCategory::create($this->company, 'Perceuses', $tools, $now);
        $paint = ProductCategory::create($this->company, 'Peinture', null, $now);
        foreach ([$tools, $drills, $paint] as $category) {
            $this->em()->persist($category);
        }
        foreach ([
            ['P1', ProductKind::Goods, '12.500', $tools, ProductTracking::None, true],
            ['P2', ProductKind::Goods, '149.900', $drills, ProductTracking::Serial, true],
            ['P3', ProductKind::Goods, '35', $paint, ProductTracking::Lot, true],
            ['P4', ProductKind::Service, '60', null, ProductTracking::None, true],
            ['P5', ProductKind::Goods, '8', $drills, ProductTracking::None, false],
        ] as [$reference, $kind, $price, $category, $tracking, $active]) {
            $details = new ProductDetails('Article '.$reference, null, $kind, $price);
            $product = Product::create($this->company, $reference, $details, $piece, $category, [], $now);
            $product->track($tracking, $now);
            $product->revise($reference, $details, $piece, $category, [], $active, $now);
            $this->em()->persist($product);
        }
        $this->em()->flush();
        [$toolsId, $drillsId, $paintId] = [$tools->getId()->toRfc4122(), $drills->getId()->toRfc4122(), $paint->getId()->toRfc4122()];
        $this->signedIn(['product.read']);

        foreach ([
            'kind[]=goods&kind[]=service' => ['P1', 'P2', 'P3', 'P4', 'P5'],
            'kind=service' => ['P4'],
            'tracking[]=lot&tracking[]=serial' => ['P2', 'P3'],
            // A category stands for every category under it.
            "categoryId[]=$toolsId" => ['P1', 'P2', 'P5'],
            "categoryId[]=$drillsId&categoryId[]=$paintId" => ['P2', 'P3', 'P5'],
            "categoryId[]=$toolsId&isActive=true" => ['P1', 'P2'],
            'unitPriceNet[min]=12.5&unitPriceNet[max]=60' => ['P1', 'P3', 'P4'],
            'unitPriceNet[min]=100' => ['P2'],
            "kind=goods&tracking=none&categoryId=$toolsId&unitPriceNet[max]=10" => ['P5'],
        ] as $query => $references) {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertSame($references, array_column($this->jsonList(), 'reference'), $query);
            self::assertSame(\count($references), $this->jsonPage()['totalItems'], $query);
        }

        foreach (['kind[]=goods&kind[]=robot', 'tracking[]=batch', 'categoryId[]=not-a-uuid', 'unitPriceNet[min]=ten', 'unitPriceNet[min]=9&unitPriceNet[max]=1'] as $refused) {
            $this->getJson($this->path().'?'.$refused);
            $this->assertFilterRefused($refused);
        }
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function product(array $changes = []): array
    {
        return [...[
            'reference' => 'ART-001',
            'name' => 'Portable 14"',
            'description' => null,
            'kind' => 'goods',
            'unitId' => $this->unitId('C62'),
            'unitPriceNet' => '1250',
            'costPrice' => null,
            'categoryId' => null,
            'barcodes' => [],
            'defaultTaxComponentIds' => [],
            'customFields' => [],
            'isActive' => true,
        ], ...$changes];
    }

    private function unitId(string $code): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }

    private function taxId(string $code): string
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax->getId()->toRfc4122();
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function path(?string $productId = null): string
    {
        return $this->companyPath().'/products'.(null === $productId ? '' : '/'.$productId);
    }
}
