<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A typed amount or quantity is asked whether it is a number by the reader that will calculate with it,
 * `Decimal::written`. PHP's `is_numeric` in front of `Decimal::of` says yes to « 1e3 », which `Decimal::of` then throws
 * on: the caller got a server error where the value is refused on its field.
 */
final class TypedDecimalsTest extends TestCase
{
    private const string SOURCES = __DIR__.'/../../src';

    public function testNoNumericGuardStandsInFrontOfADecimal(): void
    {
        $guarded = [];
        $read = 0;
        $sources = (string) realpath(self::SOURCES);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sources, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $read += preg_match_all('/Decimal::(?:of|written)\(/', $code);
            preg_match_all('/is_numeric\((\$[^()]+)\)[^;{}]*Decimal::of\(\1\)/', $code, $pairs, \PREG_OFFSET_CAPTURE);
            foreach ($pairs[1] as [$value, $at]) {
                $guarded[] = \sprintf('%s:%d asks is_numeric of %s: ask Decimal::written', substr($file->getPathname(), \strlen($sources) + 1), substr_count($code, "\n", 0, $at) + 1, $value);
            }
        }

        self::assertSame([], $guarded);
        self::assertGreaterThan(150, $read, 'the decimals read');
    }
}
