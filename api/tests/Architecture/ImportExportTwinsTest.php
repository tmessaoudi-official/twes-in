<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\ImportCatalogue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a company can bring in it can take out, in the same columns, correct in a spreadsheet and bring back: every
 * subject imported has an export, under its own key unless named here, and the exceptions say why.
 */
final class ImportExportTwinsTest extends KernelTestCase
{
    /** An import whose export carries another key: the opening stock is taken out as the stock it became. */
    private const array TWIN_NAMED = ['opening-stock' => 'stock-levels'];

    /** Imports with no export, each with its reason. */
    private const array WITHOUT_TWIN = [
        'purchase-history' => 'it only adds: a file taken out could only come back as purchases bought twice',
        'product-vendors' => 'no screen lists a product’s vendors across products yet to offer « Exporter » on',
    ];

    public function testEverySubjectImportedCanBeTakenOut(): void
    {
        $imports = self::getContainer()->get(ImportCatalogue::class);
        $exports = self::getContainer()->get(ExportCatalogue::class);
        self::assertInstanceOf(ImportCatalogue::class, $imports);
        self::assertInstanceOf(ExportCatalogue::class, $exports);

        $twins = [];
        foreach ($imports->keys() as $key) {
            if (isset(self::WITHOUT_TWIN[$key])) {
                self::assertNotContains($key, $exports->keys(), $key.' has an export now: take it off the exceptions');
                continue;
            }
            self::assertContains(self::TWIN_NAMED[$key] ?? $key, $exports->keys(), $key.' can be imported, so it can be exported');
            $twins[] = $key;
        }

        self::assertGreaterThanOrEqual(5, \count($twins), 'every import is read');
        self::assertSame([], array_diff(array_keys(self::WITHOUT_TWIN), $imports->keys()), 'an exception names an import that exists');
    }
}
