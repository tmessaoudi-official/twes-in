<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\Undo\ImportNotUndoable;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Tenancy\Infrastructure\Worker\NoLongerActing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every reason an import job can end with that is not its file's own is worded by the import screen in each language,
 * and listed among the ends the screen reads: a reason it did not know would reach the person as a code. The ends any
 * job may meet whatever it runs are worded again as an undo's and as the bin's restore's: « nothing was imported »
 * would misname them.
 */
final class ImportJobEndsWordedTest extends TestCase
{
    /** The reasons a job ends with besides its file's refusals, which RefusalReasonsTest holds. */
    private const array ENDS = [
        NoLongerActing::NOT_A_MEMBER,
        CompanyGuard::COMPANY_CLOSED,
        CompanyGuard::SUBSCRIPTION_READ_ONLY,
        CompanyGuard::SUBSCRIPTION_LOCKED,
        RunImportJob::WORKER_STOPPED,
        RunImportJob::FAILED,
        RunImportJob::NOT_FOUND,
        ImportNotUndoable::UNDONE,
        ImportNotUndoable::FINAL,
        ImportNotUndoable::STOCK_STANDS,
        RemovalNoLongerPending::RESTORED,
        RemovalNoLongerPending::FINAL,
        RunImportJob::RESTORE_CONFLICT,
        RunImportJob::RESTORE_STOCK_STANDS,
    ];
    /** What only a restore ends on, which the bin says in its own words. */
    private const array RESTORING = [RemovalNoLongerPending::RESTORED, RemovalNoLongerPending::FINAL, RunImportJob::RESTORE_CONFLICT, RunImportJob::RESTORE_STOCK_STANDS];

    /** The ends a job meets before or around its work, whatever it runs: an undo and a restore meet them too. */
    private const array ACTING = [
        NoLongerActing::NOT_A_MEMBER,
        CompanyGuard::COMPANY_CLOSED,
        CompanyGuard::SUBSCRIPTION_READ_ONLY,
        CompanyGuard::SUBSCRIPTION_LOCKED,
        RunImportJob::WORKER_STOPPED,
        RunImportJob::FAILED,
        RunImportJob::NOT_FOUND,
    ];

    private const string JOBS = '/web/src/app/shared/import/import-jobs.ts';

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        foreach (glob(\dirname(__DIR__, 3).'/web/public/i18n/import/*.json') ?: [] as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    #[DataProvider('languages')]
    public function testEveryEndIsWordedIn(string $file): void
    {
        self::assertSame([], self::unworded(self::ENDS, self::texts($file, 'import', 'errors')));
    }

    #[DataProvider('languages')]
    public function testEveryEndAnyJobMeetsIsWordedAsAnUndoIn(string $file): void
    {
        self::assertSame([], self::unworded(self::ACTING, self::texts($file, 'import', 'undo', 'ends')));
    }

    #[DataProvider('languages')]
    public function testEveryEndAnyJobMeetsIsWordedAsTheBinsRestoreIn(string $file): void
    {
        $records = \dirname($file, 2).'/records/'.basename($file);
        self::assertFileExists($records);

        self::assertSame([], self::unworded([...self::ACTING, ...self::RESTORING], self::texts($records, 'records', 'errors')));
    }

    public function testTheScreenReadsEveryEnd(): void
    {
        self::assertEqualsCanonicalizing(self::ENDS, self::listed('IMPORT_JOB_ENDS'));
    }

    public function testTheScreensWordEveryEndAnyJobMeets(): void
    {
        self::assertEqualsCanonicalizing(self::ACTING, self::listed('ACTING_ENDS'));
    }

    /** @return list<string> */
    private static function listed(string $constant): array
    {
        $types = (string) file_get_contents(\dirname(__DIR__, 3).self::JOBS);
        self::assertSame(1, preg_match('/'.$constant.' = \[(.*?)\] as const/s', $types, $match));
        preg_match_all("/'([a-z_]+)'/", $match[1] ?? '', $listed);

        return $listed[1];
    }

    /** @return array<mixed> */
    private static function texts(string $file, string ...$path): array
    {
        $texts = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($path as $key) {
            self::assertIsArray($texts);
            $texts = $texts[$key] ?? null;
        }
        self::assertIsArray($texts);

        return $texts;
    }

    /**
     * @param list<string> $ends
     * @param array<mixed> $words
     *
     * @return list<string>
     */
    private static function unworded(array $ends, array $words): array
    {
        return array_values(array_filter(
            $ends,
            static fn (string $end): bool => !\is_string($words[$end] ?? null) || '' === $words[$end],
        ));
    }

    /** A moved texts folder would leave the first case with nothing to read. */
    public function testTheTextsAreFound(): void
    {
        self::assertGreaterThanOrEqual(3, \count(iterator_to_array(self::languages())));
    }
}
