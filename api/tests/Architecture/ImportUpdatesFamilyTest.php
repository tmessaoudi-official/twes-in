<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\ImportExport\Application\ImportCatalogue;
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
}
