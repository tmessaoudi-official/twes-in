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
 * and listed among the ends the screen reads: a reason it did not know would reach the person as a code.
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
    ];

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
        $texts = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        $import = $texts['import'] ?? null;
        self::assertIsArray($import);
        $errors = $import['errors'] ?? null;
        self::assertIsArray($errors);

        self::assertSame([], array_values(array_filter(
            self::ENDS,
            static fn (string $end): bool => !\is_string($errors[$end] ?? null) || '' === $errors[$end],
        )));
    }

    public function testTheScreenReadsEveryEnd(): void
    {
        $types = (string) file_get_contents(\dirname(__DIR__, 3).'/web/src/app/import/import-types.ts');
        self::assertSame(1, preg_match('/IMPORT_JOB_ENDS = \[(.*?)\] as const/s', $types, $match));
        preg_match_all("/'([a-z_]+)'/", $match[1] ?? '', $listed);

        self::assertEqualsCanonicalizing(self::ENDS, $listed[1]);
    }

    /** A moved texts folder would leave the first case with nothing to read. */
    public function testTheTextsAreFound(): void
    {
        self::assertGreaterThanOrEqual(3, \count(iterator_to_array(self::languages())));
    }
}
