<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\RunImport;
use App\Module\Customers\Application\ManageCustomers;
use App\Module\Vendors\Application\ManageVendors;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 saves the record `record` of `table`, its column `column` becoming `value` and its version the next one, as
 * its form does; racer 1 writes that record meanwhile without anybody's form: a file importing it (`csv` into
 * `subject`), or the night marking it « À vérifier » when no file is given.
 */
final class SaveARecordBeingImported implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        $actor = Uuid::fromString($text('actor'));
        $connection = $container->get('doctrine.dbal.default_connection');

        return Signal::overlapping(
            $container,
            $index,
            Rows::int($arguments['signal'] ?? null),
            static fn (): int => self::saved($connection, $text('table'), $text('column'), $text('value'), $text('record')),
            static fn (): mixed => '' === $text('csv')
                ? self::marked($container, $company, $text('subject'), Uuid::fromString($text('record')))
                : self::imported($container, $company, $text('subject'), $text('csv'), $actor),
        );
    }

    private static function saved(Connection $connection, string $table, string $column, string $value, string $record): int
    {
        $updated = (int) $connection->executeStatement(
            \sprintf('UPDATE %s SET %s = ?, version = version + 1 WHERE id = ?', $connection->quoteSingleIdentifier($table), $connection->quoteSingleIdentifier($column)),
            [$value, $record],
        );

        return 1 === $updated ? $updated : throw new \LogicException('The race names no record to save.');
    }

    private static function marked(TestContainer $container, Company $company, string $subject, Uuid $record): bool
    {
        return 'customers' === $subject
            ? $container->get(ManageCustomers::class)->markToCheck($company, $record, 'Numéro à vérifier')
            : $container->get(ManageVendors::class)->markToCheck($company, $record, 'Numéro à vérifier');
    }

    /** @return array{bool, mixed} */
    private static function imported(TestContainer $container, Company $company, string $subject, string $csv, Uuid $actor): array
    {
        RacerContext::signedIn($container, $actor);
        $file = (string) tempnam(sys_get_temp_dir(), 'race-import-');
        try {
            file_put_contents($file, $csv);
            $catalogue = $container->get(ImportCatalogue::class);
            $rows = $container->get(SpreadsheetReader::class)->rows($file, SpreadsheetFormat::Csv);
            $report = $container->get(RunImport::class)->run($catalogue->declaration($subject), $catalogue->subject($subject, $company), $company, $rows, ImportMode::Upsert, false, $actor, hash('sha256', $csv));

            return [$report->committed, $report->rejected];
        } finally {
            @unlink($file);
        }
    }
}
