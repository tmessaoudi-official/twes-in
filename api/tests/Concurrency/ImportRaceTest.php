<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\ImportFileAndLinger;
use App\Tests\Concurrency\Support\Steps\ImportWhileSelling;
use App\Tests\Concurrency\Support\Steps\SaveARecordBeingImported;
use App\Tests\Support\MakesMovedDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The same file imported twice at the same moment. A file committed before is a warning, « déjà importé le … », never a
 * refusal (docs/SPEC.md § 7, 2026-10-09 11:12): two runs may both commit, but the later one is told, as it is when the
 * two come one after the other. A file whose rows only add, as received stock does, is where an untold second run
 * doubles what it adds unseen; a file whose rows a constraint makes unique keeps one record whichever run wins.
 */
final class ImportRaceTest extends SaleRaceTestCase
{
    use MakesMovedDocuments;

    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '1';
    }

    public function testTheSameStockFileImportedTwiceAtOnceTellsTheLaterRunItWasAlreadyImported(): void
    {
        $outcomes = Race::run(ImportFileAndLinger::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'subject' => 'opening-stock', 'mode' => 'upsert', 'actor' => $this->sellerId, 'csv' => "reference,stock_add\nART-001,5\n", 'lingerMs' => 400]);

        $described = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe().' '.json_encode($outcome->value), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        $told = 0;
        foreach ($outcomes as $outcome) {
            self::assertIsArray($outcome->value, $described);
            self::assertTrue($outcome->value['committed'] ?? null, 'a warning never stops a run: '.$described);
            $told += null === ($outcome->value['alreadyImportedAt'] ?? null) ? 0 : 1;
        }
        self::assertSame(1, $told, "the run committing second is told the file was already imported, as it is one after the other\n$described");
        self::assertSame(2, $this->runsOf('opening-stock'), 'each run kept, so each can be undone');
        self::assertSame(['11.000'], array_column($this->levels(), 'quantity'), 'one and twice five: both runs added, the second one told');
    }

    public function testTheSameCustomerFileImportedTwiceAtOnceCreatesEachCustomerOnce(): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();

        $outcomes = Race::run(ImportFileAndLinger::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'subject' => 'customers', 'mode' => 'create', 'actor' => $this->sellerId, 'csv' => "number,name\nCLI-0300,Atlas Bois\n", 'lingerMs' => 400]);

        $described = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        $committed = array_filter($outcomes, static fn (Outcome $outcome): bool => Outcome::OK === $outcome->kind && \is_array($outcome->value) && true === ($outcome->value['committed'] ?? null));
        self::assertCount(1, $committed, "one run stores the file, the other stores nothing\n$described");
        self::assertSame(1, Rows::int($this->em()->getConnection()->fetchOne("SELECT count(*) FROM customer WHERE company_id = ? AND number = 'CLI-0300'", [$this->company->getId()->toRfc4122()])), 'the customer once');
        self::assertSame(1, $this->runsOf('customers'), 'one run kept, the one that stored the customer');
    }

    /**
     * A file takes its products in the order of its rows, a sale in an order of its own: each may hold what the other
     * waits on, and PostgreSQL stops one of them. The file is run again, as a request stopped so is sent again.
     */
    public function testAStockFileStoppedByASaleOfTheSameProductsIsRunAgain(): void
    {
        $second = $this->product('ART-002');
        $place = $this->place();
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $second, 'locationId' => $place, 'quantity' => '1']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->uploadFile($this->path('import-jobs/opening-stock'), 'stock.csv', "reference,stock_add\nART-002,5\nART-001,5\n", 'file', ['mode' => 'upsert', 'dryRun' => '0']);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $job = $this->stringAt($this->json(), 'id');

        $invoice = $this->anInvoiceAt(static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0] ?? self::fail('the company has no establishment'));
        $this->em()->flush();

        $outcomes = Race::run(ImportWhileSelling::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'job' => $job, 'products' => [$this->productId, $second], 'place' => $place, 'establishment' => $this->establishment(), 'invoice' => $invoice->toRfc4122()]);

        $described = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        $connection = $this->em()->getConnection();
        self::assertSame(['status' => 'done', 'reason' => null], $connection->fetchAssociative('SELECT status, reason FROM import_job WHERE id = ?', [$job]), 'the job the sale stopped is run again');
        self::assertSame(
            ['ART-001' => '5.000', 'ART-002' => '5.000'],
            $connection->fetchAllKeyValue('SELECT p.reference, SUM(m.quantity) FROM stock_movement m JOIN product p ON p.id = m.product_id WHERE m.company_id = ? GROUP BY p.reference ORDER BY p.reference', [$this->company->getId()->toRfc4122()]),
            'one on hand, five added once by the file, one sold',
        );
        self::assertSame(1, $this->runsOf('opening-stock'), 'the file kept once');
    }

    /** @return iterable<string, array{string, string, string, string, string}> the subject, its table, the column saved, its value and the file */
    public static function recordsImported(): iterable
    {
        yield 'a customer' => ['customers', 'customer', 'notes', 'Livrer le matin', "number,name,website\nCLI-0001,Carthage Conseil,https://carthage.example\n"];
        yield 'a vendor' => ['vendors', 'vendor', 'notes', 'Livre le matin', "number,name,website\nFRN-0001,Outillage du Sud,https://outillage.example\n"];
        yield 'a product' => ['products', 'product', 'description', 'Percussion', "reference,name,unit_price_net\nART-001,Perceuse,300\n"];
        yield 'a customer marked by the night' => ['customers', 'customer', 'notes', 'Livrer le matin', ''];
        yield 'a vendor marked by the night' => ['vendors', 'vendor', 'notes', 'Livre le matin', ''];
    }

    /** A write no person's form made waits for the save it meets and is made on what that save left, both kept. */
    #[DataProvider('recordsImported')]
    public function testARecordSavedWhileItIsImportedKeepsBoth(string $subject, string $table, string $column, string $value, string $csv): void
    {
        $record = match ($subject) {
            'customers' => $this->customer(),
            'vendors' => $this->vendor(),
            default => $this->productId,
        };

        $outcomes = Race::run(SaveARecordBeingImported::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'subject' => $subject, 'table' => $table, 'column' => $column, 'value' => $value, 'record' => $record, 'csv' => $csv, 'actor' => $this->sellerId]);

        $described = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe().' '.json_encode($outcome->value), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        self::assertSame('' === $csv ? true : [true, []], $outcomes[1]->value, $described);
        $row = $this->em()->getConnection()->fetchAssociative(\sprintf('SELECT * FROM %s WHERE id = ?', $table), [$record]);
        self::assertIsArray($row);
        self::assertSame($value, $row[$column] ?? null, 'what the form saved stands: '.$described);
    }

    private function product(string $reference): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($company);
        self::assertNotNull($piece);
        $product = Product::create($company, $reference, new ProductDetails('Ponceuse', null, ProductKind::Goods, '180'), $piece, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function establishment(): string
    {
        $establishments = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId());
        self::assertNotSame([], $establishments);

        return $establishments[0]->getId()->toRfc4122();
    }

    private function place(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function runsOf(string $subject): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM import_run WHERE company_id = ? AND subject = ?', [$this->company->getId()->toRfc4122(), $subject]));
    }
}
