<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Symfony's `Date` constraint lets an empty string through, which PHP then reads as now: an optional day it guards alone
 * is recorded as today when it is cleared with one. An optional day is checked by
 * `Shared/Infrastructure/Validation/Day`; `Date` stays only beside the `NotBlank` that already refuses the empty one of a
 * required day.
 */
final class OptionalDaysTest extends TestCase
{
    public function testADayIsCheckedByTheConstraintThatRefusesAnEmptyOne(): void
    {
        $found = 0;
        $loose = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $lines = explode("\n", (string) file_get_contents($file->getPathname()));
            foreach ($lines as $at => $line) {
                $found += preg_match_all('/#\[Day\b|new Day\(/', $line);
                if (1 !== preg_match('/\bAssert\\\\Date\b/', $line)) {
                    continue;
                }
                ++$found;
                if (!str_contains(AttributesOfAProperty::around($lines, $at), 'Assert\NotBlank')) {
                    $loose[] = $file->getBasename().':'.($at + 1);
                }
            }
        }

        self::assertGreaterThanOrEqual(26, $found, 'the days of the API are found, so an empty set cannot pass');
        self::assertSame([], $loose);
    }
}
