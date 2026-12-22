<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\Undo\ReadsImportedCells;
use App\Module\Inventory\Infrastructure\Import\OpeningStockImport;
use App\Module\Products\Infrastructure\Import\ProductVendorImport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Never silent: the import page offers « Créer seulement » or « Créer ou mettre à jour » only for a file whose rows can
 * be found again and updated. Each subject says so through `updates()`, which the guide hands the screen, and this test
 * holds that word to what the subject's own code does with the choice: one that reads the mode updates, one that never
 * reads it only adds, and the screen then hides a choice that would change nothing.
 */
final class ImportUpdatesFamilyTest extends KernelTestCase
{
    public function testEverySubjectSaysWhetherItUpdatesAsItsCodeDoes(): void
    {
        $catalogue = self::getContainer()->get(ImportCatalogue::class);
        self::assertInstanceOf(ImportCatalogue::class, $catalogue);

        $read = [];
        foreach ($catalogue->keys() as $key) {
            $declaration = $catalogue->declaration($key);
            $file = (new \ReflectionClass($declaration))->getFileName();
            self::assertIsString($file);
            $readsTheMode = str_contains((string) file_get_contents($file), 'ImportMode::');
            self::assertSame($readsTheMode, $declaration->updates(), $key.': updates() says what its import does with the choice');
            $read[$key] = $declaration->updates();
        }

        self::assertGreaterThanOrEqual(7, \count($read), 'every subject is read');
        self::assertContains(false, $read, 'a subject that only adds is among them');
    }

    /**
     * « Annuler cet import » puts back what a file changed: every subject that updates reads its records back and keeps
     * what each row changed, or is listed with how its update is taken back otherwise.
     */
    public function testEverySubjectThatUpdatesCanPutBackWhatItChanged(): void
    {
        $otherwise = [
            ProductVendorImport::KEY => 'an update adds a vendor code to a link already there, kept as a created row the undo removes, or moves one from another vendor; a code moved and a link the file drops come back through PutsBackImportRemovals',
            OpeningStockImport::KEY => 'an update moves stock at a place already holding some: a movement, which ImportedStock takes back',
        ];
        $catalogue = self::getContainer()->get(ImportCatalogue::class);
        self::assertInstanceOf(ImportCatalogue::class, $catalogue);

        $readsBack = [];
        foreach ($catalogue->keys() as $key) {
            $declaration = $catalogue->declaration($key);
            $reads = $declaration instanceof ReadsImportedCells;
            if (isset($otherwise[$key])) {
                self::assertTrue($declaration->updates(), $key.': listed as updating otherwise, it updates');
                self::assertFalse($reads, $key.': reads its records back, so it is no longer listed');
                continue;
            }
            if (!$declaration->updates()) {
                continue;
            }
            self::assertTrue($reads, $key.': updates records, so it reads them back for the undo (ReadsImportedCells) or is listed with why not');
            $file = (new \ReflectionClass($declaration))->getFileName();
            self::assertIsString($file);
            self::assertStringContainsString('$context->changed(', (string) file_get_contents($file), $key.': keeps what each row changed');
            $readsBack[] = $key;
        }

        self::assertSame([], array_diff(array_keys($otherwise), $catalogue->keys()), 'every subject listed exists');
        self::assertGreaterThanOrEqual(4, \count($readsBack), 'customers, vendors, product categories and products read back');
    }
}
