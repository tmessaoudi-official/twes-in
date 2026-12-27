<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A record merged away stays, pointing at the one kept, and every figure reads the one kept. That rule is written once,
 * in `KeptRecords`, in SQL and in Doctrine's query language, so it changes in one place; this test refuses a copy
 * written by hand in either. A statement that forgets the fold altogether is caught by its own test with a merged
 * record, not here. In SQL, the entity mappings name the column, and the records engine and the declarations it reads
 * move it as data; nothing else does. In Doctrine's language a query may ask whether a record was merged away
 * (`IS NULL`) and join the one kept to read its name; what it may not write is which record stands for which.
 */
final class MergedRecordFoldTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src';

    /**
     * Paths below src/ that may name the column: the engine that writes it, the one that switches a record off and leaves an
     * alias as it stands, the large-data generator that clones it, and the fold's home.
     */
    private const array OWNERS = ['Records/', 'Erasure/', 'DataFixtures/Scale/', 'Shared/Infrastructure/Doctrine/KeptRecords.php'];

    /**
     * The queries reading `mergedInto` for something else than which record stands for which, below src/, each with what.
     */
    private const array NOT_THE_FOLD = [
        'Module/Customers/Infrastructure/Doctrine/DoctrineCustomerRepository.php' => 'the customers merged into the ones whose name was found, which are listed apart',
        'Module/Inventory/Infrastructure/Doctrine/DoctrineStockMovementRepository.php' => 'a count of the product a movement\'s own was merged into, asked row by row through the counts\' index',
    ];

    public function testOnlyTheFoldsHomeWritesItInDoctrinesLanguage(): void
    {
        $byHand = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC.'/Module', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension() && self::foldsByHand((string) file_get_contents($file->getPathname()))) {
                $byHand[] = substr($file->getPathname(), \strlen(self::SRC) + 1);
            }
        }
        sort($byHand);

        self::assertSame(array_keys(self::NOT_THE_FOLD), $byHand, 'these queries fold a merged record by hand: read it through KeptRecords::idDql, KeptRecords::amongDql or KeptRecords::askedDql');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function queries(): iterable
    {
        yield 'the alias or the one kept' => [true, "->andWhere('c.mergedInto = :customer OR (c.id = :customer AND c.mergedInto IS NULL)')"];
        yield 'its key read' => [true, "'(ec.id = :kept OR IDENTITY(ec.mergedInto) = :kept)'"];
        yield 'a list' => [true, "->andWhere('m.product IN (:products) OR p.mergedInto IN (:products)')"];
        yield 'through the one kept, joined' => [true, "->leftJoin('c.mergedInto', 'ck')->andWhere('(q.customer IN (:ids) OR ck.id IN (:ids))')"];
        yield 'whether it was merged away' => [false, "->andWhere('c.mergedInto IS NULL')"];
        yield 'the name of the one kept' => [false, "->leftJoin('c.mergedInto', 'ck')->select('CASE WHEN ck.id IS NULL THEN c.name ELSE ck.name END')"];
    }

    #[DataProvider('queries')]
    public function testAFoldIsToldFromWhatReadsTheSameField(bool $fold, string $query): void
    {
        self::assertSame($fold, self::foldsByHand($query));
    }

    /** Whether a query compares the record another was merged into, by the field or by the alias it is joined as. */
    private static function foldsByHand(string $code): bool
    {
        if (1 === preg_match('/\.mergedInto\)?\s*(=|IN\b)|=\s*(IDENTITY\()?\w+\.mergedInto\b/', $code)) {
            return true;
        }
        preg_match_all("/oin\('\w+\.mergedInto', '(\w+)'/", $code, $joined);

        return array_any($joined[1], static fn (string $kept): bool => 1 === preg_match('/\b'.$kept.'\.id\s*(=|IN\b)/', $code));
    }

    public function testOnlyTheFoldsHomeWritesItInSql(): void
    {
        $folds = 0;
        $byHand = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $path = substr($file->getPathname(), \strlen(self::SRC) + 1);
            $code = (string) file_get_contents($file->getPathname());
            $folds += substr_count($code, 'KeptRecords::');
            foreach (self::OWNERS as $owner) {
                if (str_starts_with($path, $owner)) {
                    continue 2;
                }
            }
            // A module's declarations to the records engine name the column the engine moves on a merge and its undo, and
            // those to the erasure the link that keeps the record an alias stands for.
            if (str_contains($path, '/Infrastructure/Records/') || str_contains($path, '/Infrastructure/Erasure/')) {
                continue;
            }
            // An entity maps the column by name; that is its storage, not a statement.
            $code = str_replace("JoinColumn(name: 'merged_into_id'", '', $code);
            if (str_contains($code, 'merged_into_id')) {
                $byHand[] = $path;
            }
        }

        self::assertGreaterThanOrEqual(8, $folds, 'the statements reading the record kept were found: a wrong directory finds none and passes');
        self::assertSame([], $byHand, 'these statements fold a merged record by hand: read it through KeptRecords');
    }
}
