<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Symfony's `Uuid` constraint lets an empty string through, and its loose form what no id is written as, so a field it
 * guards alone hands the processor a text `Uuid::fromString` throws on: a server error where the field should be refused.
 * An id is checked by `Shared/Infrastructure/Validation/Identifier`; `Uuid` stays only beside the `NotBlank` that already
 * refuses the empty one of a required field.
 */
final class OptionalIdentifiersTest extends TestCase
{
    /** An empty id its processor reads as an answer of its own, which StockMapTest and StockMapStepTest hold. */
    private const array EMPTY_IS_READ = ['StockDrawingResource.php' => 'locationId'];

    public function testAnIdIsCheckedByTheConstraintThatRefusesAnEmptyOne(): void
    {
        $found = 0;
        $loose = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $lines = explode("\n", (string) file_get_contents($file->getPathname()));
            foreach ($lines as $at => $line) {
                $found += substr_count($line, 'new Identifier(') + preg_match_all('/#\[Identifier\b/', $line);
                if (str_contains($line, 'Assert\All([') && str_contains($line, 'new Identifier(') && !str_contains($line, 'nullable: false')) {
                    $loose[] = $file->getBasename().':'.($at + 1).' (a list holding null)';
                }
                if (!str_contains($line, 'Assert\Uuid')) {
                    continue;
                }
                ++$found;
                $read = self::EMPTY_IS_READ[$file->getBasename()] ?? null;
                if (null !== $read && str_contains(implode("\n", \array_slice($lines, $at, 3)), 'public string $'.$read.' = \'\';')) {
                    continue;
                }
                // A constraint nested in a list of others names them on its own line; an attribute sits among its property's.
                $beside = str_contains($line, '#[Assert\Uuid') ? self::attributesAround($lines, $at) : $line;
                if (!str_contains($beside, 'Assert\NotBlank') || str_contains($line, 'strict: false')) {
                    $loose[] = $file->getBasename().':'.($at + 1);
                }
            }
        }

        self::assertGreaterThanOrEqual(60, $found, 'the ids of the API are found, so an empty set cannot pass');
        self::assertSame([], $loose);
    }

    /** @param list<string> $lines */
    private static function attributesAround(array $lines, int $at): string
    {
        $is = static fn (int $i): bool => str_starts_with(trim($lines[$i] ?? ''), '#[');
        $from = $at;
        while ($is($from - 1)) {
            --$from;
        }
        $to = $at;
        while ($is($to + 1)) {
            ++$to;
        }

        return implode("\n", \array_slice($lines, $from, $to - $from + 1));
    }
}
