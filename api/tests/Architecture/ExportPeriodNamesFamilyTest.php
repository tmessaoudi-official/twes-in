<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportsAPeriod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One canon per family: every file asked for a period is named after it (`FilePeriod`), so a folder of monthly
 * journals reads which month each is and none overwrites another. This test holds every export that reads a period
 * to say so through `ExportsAPeriod`, which the export engine names the file from, and the reports to the same canon.
 */
final class ExportPeriodNamesFamilyTest extends KernelTestCase
{
    public function testEveryExportReadingAPeriodIsNamedAfterIt(): void
    {
        $catalogue = self::getContainer()->get(ExportCatalogue::class);
        self::assertInstanceOf(ExportCatalogue::class, $catalogue);

        $periods = [];
        foreach ($catalogue->keys() as $key) {
            $declaration = $catalogue->declaration($key);
            $file = (new \ReflectionClass($declaration))->getFileName();
            self::assertIsString($file);
            $readsAPeriod = str_contains((string) file_get_contents($file), 'PeriodAsked::');
            self::assertSame($readsAPeriod, $declaration instanceof ExportsAPeriod, $key.': a file asked for a period says so, and is named after it');
            if ($readsAPeriod) {
                $periods[] = $key;
            }
        }

        self::assertGreaterThanOrEqual(4, \count($periods), 'the accountant\'s journals and tax summary are read');
    }

    public function testAReportIsNamedAfterItsPeriodTheSameWay(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2).'/src/Module/Reports/Infrastructure/Http/ReportExportController.php');

        self::assertStringContainsString('new FilePeriod(', $source, 'a report\'s file is named by the one canon');
    }
}
