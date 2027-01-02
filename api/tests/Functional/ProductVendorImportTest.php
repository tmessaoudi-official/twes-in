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
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who each product is bought from, from a file: one row per product and vendor, with the vendor's own code for it when
 * there is one. A file adds links and codes and removes none, as the product file's supplier columns do.
 */
final class ProductVendorImportTest extends ApiTestCase
{
    private const string HEADER = "product_reference,vendor_number,vendor_code\n";

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('H87', $this->company->getId());
        self::assertNotNull($unit);
        $now = self::heldNow();
        foreach (['F-001' => 'Sotumag', 'F-002' => 'Quincaillerie Sfax', 'F-003' => 'Visserie du Sud'] as $number => $name) {
            $this->em()->persist(Vendor::create($this->company, $number, new VendorProfile($name), $now));
        }
        foreach (['P-1' => 'Vis 6x40', 'P-2' => 'Cheville 8'] as $reference => $name) {
            $this->em()->persist(Product::create($this->company, $reference, new ProductDetails($name, null, ProductKind::Goods, '1'), $unit, null, [], $now));
        }
        $this->em()->flush();
    }

    public function testEachRowLinksItsProductToItsVendorWithTheVendorsCodeWhenGiven(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-001,\nP-1,F-002,QS-12\nP-2,F-002,\n");

        $this->assertImportStands();
        self::assertSame([[2, 3, 4], []], [$this->json()['created'], $this->json()['rejected']], json_encode($this->json()['rejected']) ?: '');
        $this->em()->clear();
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-1'));
        self::assertSame([['supplier', 'QS-12', 1, 'F-002']], $this->codesOf('P-1'));
        self::assertSame(['F-002'], $this->vendorsOf('P-2'));
        self::assertSame([], $this->codesOf('P-2'));
    }

    public function testAPreviewWritesNothing(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-001,SF-1\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created']);
        $this->em()->clear();
        self::assertSame([[], []], [$this->vendorsOf('P-1'), $this->codesOf('P-1')]);
    }

    /**
     * A second code of a vendor is added beside its first; a code the product holds under another of its vendors moves
     * to the one the row names, which stays linked to the first; the same file again changes nothing.
     */
    public function testAnUpsertAddsACodeMovesOneAndRemovesNothing(): void
    {
        $this->held('P-1', 'F-001', 'SF-1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $file = self::HEADER."P-1,F-001,SF-2\nP-1,F-002,SF-1\nP-2,F-003,\n";

        $this->import($file, mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[3, 4], [2], [], []], [$this->json()['created'], $this->json()['updated'], $this->json()['unchanged'], $this->json()['rejected']], json_encode($this->json()) ?: '');
        $this->em()->clear();
        self::assertSame(['F-001', 'F-002'], $this->vendorsOf('P-1'));
        self::assertSame([['supplier', 'SF-1', 1, 'F-002'], ['supplier', 'SF-2', 1, 'F-001']], $this->codesOf('P-1'));
        self::assertSame(['F-003'], $this->vendorsOf('P-2'));

        $this->import($file, mode: 'upsert', dryRun: true);
        self::assertSame([[], [], [2, 3, 4]], [$this->json()['created'], $this->json()['updated'], $this->json()['unchanged']]);
    }

    /**
     * « Remplacer » (import.product_vendors_mode): each product the file names is bought from the vendors the file names
     * for it and no other; a vendor dropped takes its codes with it, and the row says which, preview and run alike.
     * A product the file does not name keeps what it holds, and a vendor kept keeps its codes.
     */
    public function testAReplaceLeavesEachProductNamedBoughtOnlyFromItsVendors(): void
    {
        $this->held('P-1', 'F-001', 'SF-1');
        $this->linked('P-1', 'F-003');
        $this->linked('P-1', 'F-002');
        $this->linked('P-2', 'F-001');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $file = self::HEADER."P-1,F-002,\n";

        $this->import($file, mode: 'upsert', dryRun: true, choices: ['mode' => 'replace']);
        $this->assertImportStands();
        $said = [[2, 'vendor_dropped', ['number' => 'F-001', 'codes' => 1]], [2, 'vendor_dropped', ['number' => 'F-003', 'codes' => 0]]];
        self::assertSame($said, $this->dropped());
        $this->em()->clear();
        self::assertSame(['F-001', 'F-002', 'F-003'], $this->vendorsOf('P-1'), 'a preview writes nothing');

        $this->import($file, mode: 'upsert', choices: ['mode' => 'replace']);
        $this->assertImportStands();
        self::assertSame($said, $this->dropped());
        $this->em()->clear();
        self::assertSame([['F-002'], []], [$this->vendorsOf('P-1'), $this->codesOf('P-1')]);
        self::assertSame(['F-001'], $this->vendorsOf('P-2'), 'a product the file does not name keeps its vendors');
    }

    /**
     * A row naming a vendor merged away names the vendor kept: a whole list naming the old number keeps the survivor and
     * the codes it holds, rather than dropping it and linking it again bare.
     */
    public function testAReplaceNamingAVendorMergedAwayKeepsTheVendorKept(): void
    {
        $this->held('P-1', 'F-002', 'SF-2');
        $connection = $this->em()->getConnection();
        $connection->executeStatement("UPDATE vendor SET merged_into_id = (SELECT id FROM vendor WHERE number = 'F-002'), is_active = false WHERE number = 'F-003'");
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-003,\n", mode: 'upsert', choices: ['mode' => 'replace']);

        $this->assertImportStands();
        self::assertSame([], $this->dropped());
        $this->em()->clear();
        self::assertSame([['F-002'], [['supplier', 'SF-2', 1, 'F-002']]], [$this->vendorsOf('P-1'), $this->codesOf('P-1')]);
    }

    /** A company whose files of who sells what are whole lists starts the switch on « Remplacer ». */
    public function testTheCompanyMayStartTheModeOnReplace(): void
    {
        $this->linked('P-1', 'F-003');
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'import.product_vendors_mode', 'replace', self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->client->request('GET', $this->companyPath().'/imports/product-vendors');
        self::assertSame(['replace'], array_column(array_filter($this->arrayAt($this->json(), 'switches'), static fn (mixed $switch): bool => \is_array($switch) && 'mode' === ($switch['key'] ?? null)), 'answer'));

        $this->import(self::HEADER."P-1,F-001,\n", mode: 'upsert');

        $this->assertImportStands();
        $this->em()->clear();
        self::assertSame(['F-001'], $this->vendorsOf('P-1'));
    }

    /** A whole list restates the links it keeps: « create » refuses every known row, so a replace asks to update. */
    public function testAReplaceInCreateModeIsRefusedSayingSo(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-002,\n", choices: ['mode' => 'replace']);

        $this->assertImportStopped();
        self::assertSame([[2, 'vendor_number', 'replace_needs_upsert']], \array_map(static fn (mixed $row): array => \is_array($row) ? [$row['line'], $row['column'], $row['code']] : [], $this->arrayAt($this->json(), 'rejected')));
    }

    /** Dropping a vendor drops its codes, which are read with costs: replace is offered to whoever may read them. */
    public function testReplaceIsOfferedOnlyToWhoeverReadsCosts(): void
    {
        $this->linked('P-1', 'F-003');
        $this->signedIn(['product.read', 'product.write']);
        $this->client->request('GET', $this->companyPath().'/imports/product-vendors');
        self::assertSame([], array_filter($this->arrayAt($this->json(), 'switches'), static fn (mixed $switch): bool => \is_array($switch) && 'mode' === ($switch['key'] ?? null)));

        $this->import("product_reference,vendor_number\nP-1,F-001\n", mode: 'upsert', choices: ['mode' => 'replace']);

        $this->assertImportStands();
        $this->em()->clear();
        self::assertSame(['F-001', 'F-003'], $this->vendorsOf('P-1'), 'an answer to a switch not offered is never read');
    }

    /** In "create" mode a product already bought from the vendor is said so, as every subject says it of a known row. */
    public function testCreatingAPairAlreadyLinkedIsRefused(): void
    {
        $this->held('P-1', 'F-001', 'SF-1');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-001,SF-9\n");

        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame(['vendor_number', 'already_exists'], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null]);
        $this->em()->clear();
        self::assertSame([['supplier', 'SF-1', 1, 'F-001']], $this->codesOf('P-1'));
    }

    /** @return iterable<string, array{string, string, string, array<string, int|string>}> */
    public static function refusedRows(): iterable
    {
        yield 'a product the company does not have' => ['P-404,F-001,', 'product_reference', 'unknown_product', ['reference' => 'P-404']];
        yield 'a vendor the company does not have' => ['P-1,F-404,', 'vendor_number', 'unknown_vendor', ['number' => 'F-404']];
        yield 'no product' => [',F-001,', 'product_reference', 'value_required', []];
        yield 'no vendor' => ['P-1,,SF-1', 'vendor_number', 'value_required', []];
        yield 'a code another product holds' => ['P-1,F-001,SF-2', 'vendor_code', 'barcode_taken', ['reference' => 'P-2']];
    }

    /** @param array<string, int|string> $params */
    #[DataProvider('refusedRows')]
    public function testARefusedRowNamesItsCell(string $row, string $column, string $code, array $params): void
    {
        $this->held('P-2', 'F-002', 'SF-2');
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER.$row."\n", dryRun: true);

        $this->assertImportStands();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame([$column, $code, $params], [$rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null, $rejected[0]['params'] ?? null]);
    }

    /**
     * Who a product is bought from is read with the product, so whoever writes products links them; a vendor's own code
     * is read with costs, so its column is not offered to anybody else.
     */
    public function testWhoSeesNoCostLinksVendorsButIsOfferedNoCodeColumn(): void
    {
        $this->signedIn(['product.read', 'product.write']);

        $this->client->request('GET', $this->companyPath().'/imports/product-vendors', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['product_reference', 'vendor_number'], \array_map(static fn (mixed $column): mixed => \is_array($column) ? $column['key'] ?? null : null, $this->arrayAt($this->json(), 'columns')));

        $this->import("product_reference,vendor_number\nP-1,F-001\n");
        self::assertSame([2], $this->json()['created'] ?? null, json_encode($this->json()) ?: '');
        $this->em()->clear();
        self::assertSame(['F-001'], $this->vendorsOf('P-1'));

        $this->import(self::HEADER."P-2,F-001,SF-1\n");
        $this->assertImportStopped();
        self::assertSame(['unknown_columns', ['vendor_code']], [$this->json()['error'] ?? null, $this->json()['columns'] ?? null]);
    }

    /** A company that keeps no vendors has none to name. */
    public function testWithTheVendorsSwitchedOffThereIsNothingToImport(): void
    {
        $this->em()->persist(ModuleState::of($this->company, 'vendors', false, self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->client->request('GET', $this->companyPath().'/imports/product-vendors', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheGuideNamesTheColumnsAndThePairARowIsFoundBy(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->client->request('GET', $this->companyPath().'/imports/product-vendors', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $columns = \array_map(static fn (mixed $column): array => \is_array($column) ? [$column['key'] ?? null, $column['required'] ?? null] : [], $this->arrayAt($this->json(), 'columns'));
        self::assertSame([['product_reference', true], ['vendor_number', true], ['vendor_code', false]], $columns);
        self::assertSame(['product_reference', 'vendor_number'], $this->json()['identity'] ?? null);
    }

    /**
     * Who the products listed are bought from, a row for each vendor of each and each of that vendor's codes, under the
     * words, filters and order the products list is asked with: what is taken out is brought back unchanged.
     */
    public function testWhoEachProductListedIsBoughtFromIsAFileTheImportTakesBackAsItIs(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);
        $this->import(self::HEADER."P-1,F-001,SF-1\nP-1,F-001,SF-2\nP-1,F-003,\nP-2,F-002,QS-9\n");
        $this->assertImportStands();
        self::assertSame([[2, 3, 4, 5], []], [$this->json()['created'], $this->json()['rejected']], 'a vendor’s second code is a row of its own, a new link’s included');
        $this->stepUp('password-1234');

        $file = $this->exported('');

        self::assertSame(['product_reference,vendor_number,vendor_code', 'P-1,F-001,SF-1', 'P-1,F-001,SF-2', 'P-1,F-003,', 'P-2,F-002,QS-9'], $file);
        $this->import(implode("\n", $file)."\n", mode: 'upsert', dryRun: true);
        self::assertSame([[], [], [2, 3, 4, 5], []], [$this->json()['created'], $this->json()['updated'], $this->json()['unchanged'], $this->json()['rejected']], 'what a company takes out it brings back unchanged');

        self::assertSame(['product_reference,vendor_number,vendor_code', 'P-2,F-002,QS-9'], $this->exported('?q=cheville'), 'the products the list shows');
        self::assertSame(['product_reference,vendor_number,vendor_code', 'P-2,F-002,QS-9', 'P-1,F-001,SF-1', 'P-1,F-001,SF-2', 'P-1,F-003,'], $this->exported('?order[reference]=desc'), 'in the order it shows them');
    }

    public function testTheSameCodeOfAVendorTwiceInAFileIsStillOneRowTooMany(): void
    {
        $this->signedIn(['product.read', 'product.write', 'product.cost.read']);

        $this->import(self::HEADER."P-1,F-001,SF-1\nP-1,F-001,SF-1\nP-2,F-001,\nP-2,F-001,\n", dryRun: true);

        $rejected = \array_map(static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['code'] ?? null] : [], $this->arrayAt($this->json(), 'rejected'));
        self::assertSame([[3, 'duplicate_in_file'], [5, 'duplicate_in_file']], $rejected);
    }

    /** A vendor's own code is read with costs: without them the file names each vendor once and says nothing of codes. */
    public function testWhoSeesNoCostTakesOutTheVendorsAndNoCode(): void
    {
        $this->held('P-1', 'F-001', 'SF-1');
        $this->linked('P-1', 'F-002');
        $this->signedIn(['product.read']);
        $this->stepUp('password-1234');

        self::assertSame(['product_reference,vendor_number', 'P-1,F-001', 'P-1,F-002'], $this->exported(''));
    }

    public function testWithTheVendorsSwitchedOffThereIsNothingToTakeOut(): void
    {
        $this->em()->persist(ModuleState::of($this->company, 'vendors', false, self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['product.read', 'product.write']);

        $this->postJson($this->companyPath().'/exports/product-vendors.csv', null);

        self::assertResponseStatusCodeSame(404);
    }

    /** @return list<string> the lines of the file asked for with this query, its header first */
    private function exported(string $query): array
    {
        $this->exportFile($this->companyPath().'/exports/product-vendors.csv'.$query);
        self::assertResponseIsSuccessful();
        $file = ltrim($this->client->getInternalResponse()->getContent(), "\xEF\xBB\xBF");

        return array_values(array_filter(\array_map(trim(...), explode("\n", $file)), static fn (string $line): bool => '' !== $line));
    }

    private function held(string $reference, string $number, string $code): void
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['reference' => $reference]);
        $vendor = $this->em()->getRepository(Vendor::class)->findOneBy(['number' => $number]);
        self::assertInstanceOf(Product::class, $product);
        self::assertInstanceOf(Vendor::class, $vendor);
        $product->replaceBarcodes([new BarcodeLine(BarcodeRole::Supplier, new Barcode($code), 1, $vendor)], self::heldNow());
        self::inATransaction(fn () => $this->em()->flush());
    }

    private function linked(string $reference, string $number): void
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['reference' => $reference]);
        $vendor = $this->em()->getRepository(Vendor::class)->findOneBy(['number' => $number]);
        self::assertInstanceOf(Product::class, $product);
        self::assertInstanceOf(Vendor::class, $vendor);
        $product->replaceVendors([...$product->getVendors(), $vendor], self::heldNow());
        self::inATransaction(fn () => $this->em()->flush());
    }

    /** @return list<array{mixed, mixed, mixed}> the report's notes of a vendor dropped: line, code, params */
    private function dropped(): array
    {
        $notes = array_values(array_filter($this->arrayAt($this->json(), 'notes'), static fn (mixed $note): bool => \is_array($note) && 'vendor_dropped' === ($note['code'] ?? null)));

        return \array_map(static fn (array $note): array => [$note['line'] ?? null, $note['code'], $note['params'] ?? null], $notes);
    }

    /** @return list<string> */
    private function vendorsOf(string $reference): array
    {
        return \array_map(static fn (Vendor $vendor): string => $vendor->getNumber(), $this->product($reference)->getVendors());
    }

    /** @return list<array{string, string, int, string|null}> by code */
    private function codesOf(string $reference): array
    {
        $codes = \array_map(static fn (ProductBarcode $row): array => [$row->getRole()->value, $row->getCode(), $row->getQuantity(), $row->getSupplier()?->getNumber()], $this->product($reference)->getBarcodes());
        usort($codes, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        return $codes;
    }

    private function product(string $reference): Product
    {
        $product = $this->em()->getRepository(Product::class)->findOneBy(['reference' => $reference]);
        self::assertInstanceOf(Product::class, $product);

        return $product;
    }

    /** @param array<string, string> $choices */
    private function import(string $contents, string $mode = 'create', bool $dryRun = false, array $choices = []): void
    {
        $this->importFile($this->companyPath().'/import-jobs/product-vendors', 'product-vendors.csv', $contents, ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0', 'choices' => $choices]);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('shop@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('shop@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
