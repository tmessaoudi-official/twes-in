<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\Export\ExportCatalogue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One canon per family: a file writes a moment one way, `FileMoments`, as the company chose (`export.moments`), so the
 * activity journal and the stock movements no longer differ, one on the company's clock with no zone and the other in
 * UTC. This test holds every export to write no moment of its own; a day (`Y-m-d`) is not a moment and stays free.
 */
final class ExportMomentsFamilyTest extends KernelTestCase
{
    /** A format writing a time of day or an instant. */
    private const string MOMENT_FORMAT = '/H:i|\\\\?DATE_(ATOM|RFC\w*|ISO8601\w*|COOKIE|RSS|W3C)\b|->format\(\s*[\'"][cUr][\'"]\s*\)/';

    public function testNoExportWritesAMomentOutsideTheCanon(): void
    {
        $catalogue = self::getContainer()->get(ExportCatalogue::class);
        self::assertInstanceOf(ExportCatalogue::class, $catalogue);

        $sources = [\dirname(__DIR__, 2).'/src/Module/Reports/Infrastructure/Http/ReportExportController.php'];
        foreach ($catalogue->keys() as $key) {
            $file = (new \ReflectionClass($catalogue->declaration($key)))->getFileName();
            self::assertIsString($file);
            $sources[] = $file;
        }

        $canon = 0;
        foreach (array_unique($sources) as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(self::MOMENT_FORMAT, $source, basename($file).' writes a moment through FileMoments, as the company chose');
            if (str_contains($source, 'ExportMomentsSettings::of(')) {
                ++$canon;
            }
        }

        self::assertGreaterThanOrEqual(2, $canon, 'the activity journal and the stock movements write their moments through the canon');
    }
}
