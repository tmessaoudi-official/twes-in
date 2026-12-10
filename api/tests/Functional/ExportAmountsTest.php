<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportsAPeriod;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use Symfony\Component\HttpFoundation\Response;

/**
 * An amount reads the same in every file a company takes out: at its currency's decimals, two for the euro, whether it
 * was stored with three as every amount column is, read from a document or summed by a report. A company in euros
 * shows it, where the dinar's three decimals are also the columns' and would hide a file left unformatted.
 */
final class ExportAmountsTest extends ApiTestCase
{
    /**
     * Columns whose names read as amounts but are not at the currency's decimals: a price or a cost is kept to four, as
     * its import takes it back.
     */
    private const array NOT_AMOUNTS = [
        'unit_price_net' => 'a price, four decimals',
        'unit_price_gross' => 'a price, four decimals',
        'cost_price' => 'a cost, four decimals',
        'cost_price_gross' => 'a cost, four decimals',
    ];

    /** A column a name says holds money, which the file must say it writes at the currency's decimals. */
    private const string READS_AS_AMOUNT = '/(^|_)(amount|total|net|gross|tax|base|withholding|paid|credited|due|balance)($|_)/';

    /** A column named after what it says of a figure, its code, rate, day or account, is no amount itself. */
    private const string NAMES_NO_AMOUNT = '/_(codes?|rates?|dates?|on|accounts?|methods?|references?|numbers?)$/';

    private const string AT_TWO = '/^-?\d+\.\d{2}$/';

    private Company $company;
    private string $customerId;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company->reviseProfile(new CompanyProfile(
            legalName: 'Atelier Durand SARL',
            identifiers: ['siren' => '732829320', 'siret' => '73282932000074', 'vat_number' => 'FR44732829320'],
            addressLine1: '12 rue des Forges',
            postalCode: '69007',
            city: 'Lyon',
        ), self::heldNow());
        $this->em()->flush();
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->company), 'document.late_payment_rate', SettingLevel::Company, 'trois fois le taux d’intérêt légal', null);
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('FR', 'standard');
        self::assertNotNull($regime);
        $profile = new CustomerProfile(CustomerKind::Company, 'Garage Martin', 'Garage Martin SAS', ['siren' => '542065479', 'vat_number' => 'FR82542065479'], billingAddress: new PostalAddress('3 avenue Foch', null, '75016', 'Paris', 'FR'));
        $customer = Customer::create($this->company, 'CLI-0001', $profile, null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Clé dynamométrique', null, ProductKind::Service, '12.5'), $unit, null, [$this->tax('TVA20')->getId()], self::heldNow());
        $this->em()->persist($product);
        $vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Fournitures Lyonnaises', paymentTermsDays: 30), self::heldNow());
        $this->em()->persist($vendor);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->productId = $product->getId()->toRfc4122();

        $this->createUser('owner@twes.local', 'password-1234', $this->company);
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->stepUp('password-1234');
        $this->september($vendor->getId()->toRfc4122());
    }

    public function testEveryAmountAFileWritesIsAtTheCurrencysDecimals(): void
    {
        $catalogue = static::getContainer()->get(ExportCatalogue::class);
        $read = [];
        foreach ($catalogue->keys() as $subject) {
            $declaration = $catalogue->declaration($subject);
            $declared = $declaration instanceof WritesAmounts ? $declaration->amountColumns() : [];
            [$header, $rows] = $this->file('/exports/'.$subject.'.csv'.($declaration instanceof ExportsAPeriod ? '?from=2026-09-01&to=2026-09-30' : ''));
            foreach ($header as $column) {
                if (1 === preg_match(self::READS_AS_AMOUNT, $column) && 1 !== preg_match(self::NAMES_NO_AMOUNT, $column) && !isset(self::NOT_AMOUNTS[$column])) {
                    self::assertContains($column, $declared, $subject.' writes '.$column.', which reads as an amount, without saying it is one');
                }
            }
            foreach ($declared as $column) {
                self::assertContains($column, $header, $subject.' says it writes '.$column);
                $read[$subject] = ($read[$subject] ?? 0) + $this->atTwo($rows, $column, $subject);
            }
        }

        // Every file that writes money was read with money in it, the files whose rows the fixture gives at least.
        $subjects = array_keys(array_filter($read));
        sort($subjects);
        self::assertSame(['delivery-notes', 'expenses', 'invoices', 'payments-journal', 'purchases-journal', 'sales-journal', 'vat-summary'], $subjects);
    }

    public function testEveryAmountAReportFileWritesIsAtTheCurrencysDecimals(): void
    {
        $this->getJson($this->path().'/reports');
        self::assertResponseIsSuccessful();
        $reports = $this->json()['reports'] ?? $this->json();
        self::assertIsArray($reports);
        $read = 0;
        foreach ($reports as $report) {
            self::assertIsArray($report);
            $key = $report['key'] ?? null;
            self::assertIsString($key);
            $columns = $report['columns'] ?? null;
            self::assertIsArray($columns, $key);
            $amounts = [];
            foreach ($columns as $column) {
                if (\is_array($column) && 'amount' === ($column['kind'] ?? null) && \is_string($column['key'] ?? null)) {
                    $amounts[] = $column['key'];
                }
            }
            [$header, $rows] = $this->file('/reports/'.$key.'/export.csv'.(true === ($report['periodic'] ?? true) ? '?from=2026-09-01&to=2026-09-30' : ''));
            foreach ($amounts as $column) {
                // A report heads a column of its series with its params, `late(days=30)`: read every heading it starts.
                foreach ($header as $heading) {
                    if ($heading === $column || str_starts_with($heading, $column.'(')) {
                        $read += $this->atTwo($rows, $heading, $key);
                    }
                }
            }
        }

        self::assertGreaterThan(0, $read, 'a report wrote an amount the fixture gives');
    }

    /** @param list<array<string, string>> $rows the cells read, each one empty or at two decimals */
    private function atTwo(array $rows, string $column, string $named): int
    {
        $read = 0;
        foreach ($rows as $index => $row) {
            $cell = $row[$column] ?? '';
            if ('' === $cell) {
                continue;
            }
            self::assertMatchesRegularExpression(self::AT_TWO, $cell, \sprintf('%s, row %d, %s', $named, $index + 1, $column));
            ++$read;
        }

        return $read;
    }

    /** One invoice issued, paid in part, one delivery note drafted, one expense in the books with no tax, one with. */
    private function september(string $vendorId): void
    {
        $invoice = $this->invoice();
        $this->postJson($this->path().'/invoices/'.$invoice.'/issue', null);
        self::assertResponseIsSuccessful();
        $this->pastFiscalGuard('places an issued invoice on a day of the period the journals read', 'UPDATE invoice SET issue_date = :day WHERE id = :id', ['day' => '2026-09-10', 'id' => $invoice]);
        $this->postJson($this->path().'/invoices/'.$invoice.'/payments', ['date' => self::dayOf($this->company), 'amount' => '7.5', 'method' => 'transfer']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->em()->getConnection()->executeStatement("UPDATE payment SET payment_date = '2026-09-15' WHERE invoice_id = :id", ['id' => $invoice]);

        $this->postJson($this->path().'/delivery-notes', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'deliveryDate' => null,
            'deliveryAddressLine1' => null,
            'deliveryAddressLine2' => null,
            'deliveryPostalCode' => null,
            'deliveryCity' => null,
            'deliveryCountryCode' => null,
            'customerReference' => null,
            'remarksPrinted' => null,
            'notesInternal' => null,
            'lines' => [['productId' => $this->productId, 'quantity' => '1']],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson($this->path().'/expense-categories', ['name' => 'Fournitures', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        foreach ([['2026-09-05', [$this->taxId('TVA20')]], ['2026-09-06', []]] as [$day, $taxes]) {
            $this->postJson($this->path().'/expenses', [
                'date' => $day,
                'reference' => 'F-'.$day,
                'description' => 'Fournitures',
                'vendorId' => $vendorId,
                'categoryId' => $category,
                'lines' => [['amountNet' => '12.5', 'taxComponentIds' => $taxes]],
                'documentTaxComponentIds' => [],
                'notes' => null,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $this->postJson($this->path().'/expenses/'.$this->stringAt($this->json(), 'id').'/record', null);
            self::assertResponseIsSuccessful();
        }
    }

    private function invoice(): string
    {
        $this->postJson($this->path().'/invoices', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['productId' => $this->productId, 'description' => 'Clé dynamométrique', 'quantity' => '1', 'unitPriceNet' => '12.5', 'taxComponentIds' => [$this->taxId('TVA20')]]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array{list<string>, list<array<string, string>>} the file's header, and its rows by it */
    private function file(string $address): array
    {
        $this->client->request('GET', $this->path().$address);
        self::assertResponseIsSuccessful($address);
        $lines = array_values(array_filter(explode("\n", $this->client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
        $header = array_map(strval(...), str_getcsv(ltrim($lines[0] ?? '', "\xEF\xBB\xBF"), escape: ''));

        return [$header, array_map(static fn (string $line): array => array_combine($header, array_map(strval(...), str_getcsv($line, escape: ''))), \array_slice($lines, 1))];
    }

    private function tax(string $code): TaxComponent
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax, $code);

        return $tax;
    }

    private function taxId(string $code): string
    {
        return $this->tax($code)->getId()->toRfc4122();
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
