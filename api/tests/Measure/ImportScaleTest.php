<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Measure;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\ImportExport\Application\ImportSettings;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Functional\ApiTestCase;

/**
 * How long a file of N rows takes on the import worker's handler, and how much memory it takes beyond what the process
 * held before, for each subject and each way a file is run: created, previewed, every row an update, every row refused,
 * undone and put back. Run by make measure-imports, one process per case, which appends a line to
 * api/var/measure/imports.tsv; never part of the suite. The rows are the guide's own examples, each code made unique and
 * every barcode a valid one, so each row does what a shop's full row does.
 */
final class ImportScaleTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';
    /** The vendor every row naming one names, created before the file. */
    private const string VENDOR = 'FRN-0001';
    /** The establishment's own place, which every row naming a place names. */
    private const string PLACE = '000';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Mesure');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        static::getContainer()->get(ManageStockLocations::class)->defaultOf(static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]);
        $this->createUser('mesure@twes.local', self::PASSWORD, $this->company);
        $this->login('mesure@twes.local', self::PASSWORD);
        // Bank details ask who is at the screen: proved once, the case's clock held still.
        $this->stepUp(self::PASSWORD);
    }

    public function testAFileOfTheRowsAsked(): void
    {
        $subject = self::env('MEASURE_SUBJECT');
        $rows = (int) self::env('MEASURE_ROWS');
        $mode = self::env('MEASURE_MODE');
        self::assertGreaterThan(0, $rows);
        // The ceiling is what is measured, so the platform's own is lifted above the file for this run.
        $this->em()->persist(new Setting(SettingAddress::platform(), ImportSettings::MAX_ROWS, $rows + 1, self::heldNow()));
        $this->em()->flush();

        $this->committed('vendors', self::csv(['number', 'name'], [[self::VENDOR, 'Aciers du Sud']]));
        if (\in_array($subject, ['product-vendors', 'purchase-history', 'opening-stock'], true)) {
            $this->committed('products', self::csv(['reference', 'name', 'kind', 'unit_price_net'], \array_map(static fn (int $i): array => [self::reference($i), 'Article '.$i, 'goods', '1.000'], range(1, $rows))));
        }

        $file = 'rejected' === $mode ? $this->refusedFile($subject, $rows) : $this->file($subject, $rows);
        $dryRun = 'preview' === $mode;
        if ('update' === $mode) {
            $this->committed($subject, $file);
        }
        if (\in_array($mode, ['undo', 'restore'], true)) {
            $run = $this->arrayAt($this->committed($subject, $file), 'report')['run'] ?? null;
            self::assertIsString($run);
            $path = 'import-runs/'.$run.'/undo-job';
            if ('restore' === $mode) {
                $removal = $this->arrayAt($this->measured('POST', $path, null, null), 'report')['removal'] ?? null;
                self::assertIsString($removal);
                $path = 'record-removals/'.$removal.'/restore-job';
            }
            $this->record($subject, $rows, $mode, \strlen($file), $this->measured('POST', $path, null, null));

            return;
        }
        $this->record($subject, $rows, $mode, \strlen($file), $this->measured('FILE', 'import-jobs/'.$subject, $file, ['mode' => 'update' === $mode ? 'upsert' : 'create', 'dryRun' => $dryRun ? '1' : '0']));
    }

    /**
     * A job queued, then handed to the handler alone under the clock and the memory counter.
     *
     * @param array<string, string>|null $parameters
     *
     * @return array{status: string, reason: mixed, report: array<mixed>, seconds: float, peak: int} the ended job, with what it took
     */
    private function measured(string $how, string $path, ?string $file, ?array $parameters): array
    {
        $at = '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$path;
        if ('FILE' === $how) {
            $this->uploadFile($at, 'mesure.csv', (string) $file, 'file', $parameters ?? []);
        } else {
            $this->postJson($at, null);
        }
        self::assertResponseStatusCodeSame(202, (string) $this->client->getResponse()->getContent());
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        $id = $answer['id'] ?? null;
        self::assertIsString($id);

        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $started = hrtime(true);
        $this->deliverQueued();
        $seconds = (hrtime(true) - $started) / 1e9;
        $peak = memory_get_peak_usage() - $before;

        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, reason, report FROM import_job WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        $report = null === $row['report'] ? [] : json_decode(Rows::text($row['report']), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);

        return ['status' => Rows::text($row['status']), 'reason' => $row['reason'], 'report' => $report, 'seconds' => $seconds, 'peak' => $peak];
    }

    /** @return array{status: string, reason: mixed, report: array<mixed>, seconds: float, peak: int} */
    private function committed(string $subject, string $file): array
    {
        $job = $this->measured('FILE', 'import-jobs/'.$subject, $file, ['mode' => 'create', 'dryRun' => '0']);
        $report = $this->arrayAt($job, 'report');
        self::assertSame(['done', true, []], [$job['status'], $report['committed'] ?? null, $report['rejected'] ?? null], $subject.' '.json_encode($job));

        return $job;
    }

    /** @param array{status: string, reason: mixed, report: array<mixed>, seconds: float, peak: int} $job */
    private function record(string $subject, int $rows, string $mode, int $bytes, array $job): void
    {
        $report = $this->arrayAt($job, 'report');
        $counted = static fn (string $key): int => \is_array($report[$key] ?? null) ? \count($report[$key]) : 0;
        $expected = match ($mode) {
            'rejected' => 'done' === $job['status'] && false === ($report['committed'] ?? null) && $counted('rejected') >= $rows,
            'undo', 'restore' => 'done' === $job['status'],
            default => 'done' === $job['status'] && [] === ($report['rejected'] ?? null),
        };
        self::assertTrue($expected, $subject.' '.$mode.' '.json_encode(['status' => $job['status'], 'reason' => $job['reason'], 'rejected' => \array_slice(\is_array($report['rejected'] ?? null) ? $report['rejected'] : [], 0, 3)]));

        $out = \dirname(__DIR__, 2).'/var/measure';
        if (!is_dir($out)) {
            mkdir($out, 0o775, true);
        }
        file_put_contents($out.'/imports.tsv', implode("\t", [
            $subject, $mode, $rows, $bytes, \sprintf('%.2f', $job['seconds']), \sprintf('%.1f', $job['peak'] / 1048576),
            $counted('created'), $counted('updated'), $counted('rejected'),
        ])."\n", \FILE_APPEND);
    }

    private function file(string $subject, int $rows): string
    {
        $range = range(1, $rows);

        return match ($subject) {
            'product-categories' => self::csv(['name', 'parent'], \array_map(static fn (int $i): array => [1 === $i ? 'Quincaillerie' : 'Rayon '.$i, 1 === $i ? '' : 'Quincaillerie'], $range)),
            'products' => self::csv(
                ['reference', 'name', 'kind', 'tracking', 'unit_code', 'unit_price_net', 'cost_price', 'barcode', 'pack_barcode', 'pack_quantity', 'supplier_number', 'supplier_code', 'active', 'home_location', 'reorder_point', 'stock_add', 'location'],
                \array_map(static fn (int $i): array => [self::reference($i), 'Vis 6x40 zinguée '.$i, 'goods', 'none', 'H87', '0.4500', '0.2200', self::gtin('619'.str_pad((string) $i, 9, '0', \STR_PAD_LEFT)), self::gtin('1619'.str_pad((string) $i, 9, '0', \STR_PAD_LEFT)), '12', self::VENDOR, 'SF-'.$i, 'yes', self::PLACE, '12', '24', self::PLACE], $range),
            ),
            'customers' => self::csv(
                ['number', 'kind', 'name', 'legal_name', 'email', 'phone', 'website', 'billing_line1', 'billing_line2', 'billing_postal_code', 'billing_city', 'billing_country_code', 'default_discount_rate', 'payment_terms_days', 'credit_limit', 'document_language', 'active'],
                \array_map(static fn (int $i): array => ['CLI-'.$i, 'company', 'Boulangerie Mercier '.$i, 'Mercier '.$i.' SARL', 'contact'.$i.'@mercier.fr', '+33 1 23 45 67 89', 'https://mercier.fr', '12 rue des Lilas', 'Bâtiment C', '75011', 'Paris', 'FR', '5.000', '30', '5000', 'fr', 'yes'], $range),
            ),
            'vendors' => self::csv(
                ['number', 'name', 'legal_name', 'email', 'phone', 'website', 'line1', 'postal_code', 'city', 'country_code', 'iban', 'bic', 'payment_terms_days', 'active'],
                \array_map(static fn (int $i): array => ['FRN-V'.$i, 'Aciers du Sud '.$i, 'Aciers du Sud '.$i.' SARL', 'compta'.$i.'@aciers.tn', '+216 71 000 000', 'https://aciers.tn', '12 rue de la Fonderie', '2033', 'Megrine', 'TN', 'TN5910006035183598478831', 'BIATTNTT', '30', 'yes'], $range),
            ),
            'product-vendors' => self::csv(['product_reference', 'vendor_number', 'vendor_code'], \array_map(static fn (int $i): array => [self::reference($i), self::VENDOR, 'SF-'.$i], $range)),
            'purchase-history' => self::csv(['product_reference', 'vendor_number', 'date', 'invoice_number', 'quantity', 'unit_cost'], \array_map(static fn (int $i): array => [self::reference($i), self::VENDOR, '2025-06-10', 'FA-2025-'.$i, '72', '1.6882'], $range)),
            'opening-stock' => self::csv(['reference', 'location_code', 'stock_add', 'unit_cost'], \array_map(static fn (int $i): array => [self::reference($i), self::PLACE, '24', '0.2200'], $range)),
            default => throw new \LogicException('No file is made for '.$subject.'.'),
        };
    }

    /** Every row refused on its first required value, after the rest of the row was read as the full one is. */
    private function refusedFile(string $subject, int $rows): string
    {
        $lines = explode("\n", rtrim($this->file($subject, $rows), "\n"));
        $header = \array_map(static fn (?string $cell): string => (string) $cell, str_getcsv((string) array_shift($lines), ',', '"', ''));
        $required = ['product-categories' => 'name', 'products' => 'name', 'customers' => 'name', 'vendors' => 'name', 'product-vendors' => 'vendor_number', 'purchase-history' => 'unit_cost', 'opening-stock' => 'reference'][$subject];
        $at = array_search($required, $header, true);
        self::assertIsInt($at);

        return self::csv($header, \array_map(static function (string $line) use ($at): array {
            $cells = str_getcsv($line, ',', '"', '');
            $cells[$at] = '';

            return array_values(\array_map(static fn (?string $cell): string => (string) $cell, $cells));
        }, $lines));
    }

    private static function reference(int $i): string
    {
        return 'M-'.$i;
    }

    /** The digits given, completed by their GS1 check digit. */
    private static function gtin(string $digits): string
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $sum += (int) $digit * (0 === $position % 2 ? 3 : 1);
        }

        return $digits.((10 - $sum % 10) % 10);
    }

    /**
     * @param list<string>       $header
     * @param list<list<string>> $rows
     */
    private static function csv(array $header, array $rows): string
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        foreach ([$header, ...$rows] as $row) {
            fputcsv($out, $row, ',', '"', '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, $name.' names what to measure: run make measure-imports.');

        return $value;
    }
}
