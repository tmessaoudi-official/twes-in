<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A paged list counts its rows with a plain COUNT(id), through the one `CountedPage`. Doctrine's defaults count a SELECT
 * DISTINCT of every column of the row, 8.4 s for a million invoices, or a COUNT(DISTINCT id), which sorts every id. A
 * list whose joins repeat a row would count it twice there: it must ask for those rows with EXISTS instead.
 */
final class PaginatorCountTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src';

    public function testEveryPagedListCountsThroughTheOnePlainCount(): void
    {
        $lists = 0;
        $byHand = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension() || 'CountedPage.php' === $file->getFilename()) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $lists += substr_count($code, 'CountedPage::of(');
            if (str_contains($code, 'new Paginator(')) {
                $byHand[] = $file->getPathname();
            }
        }

        self::assertGreaterThanOrEqual(12, $lists, 'the paged lists were found: a wrong directory finds none and passes');
        self::assertSame([], $byHand, 'a Paginator built by hand counts a SELECT DISTINCT, or sorts every id: use CountedPage');
    }
}
