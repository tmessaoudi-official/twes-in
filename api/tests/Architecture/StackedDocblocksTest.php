<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * What a member's docblock says is that member's. PHP keeps only the last of two docblocks one on the other, so the
 * first is read by no tool and, left there when a member was inserted under it, tells a person about another one.
 */
final class StackedDocblocksTest extends TestCase
{
    public function testNoDocblockIsLeftAboveAnother(): void
    {
        $read = 0;
        $stacked = [];
        foreach (['src', 'tests'] as $folder) {
            $root = \dirname(__DIR__, 2).'/'.$folder;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                    continue;
                }
                ++$read;
                $above = false;
                foreach (\PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                    if ($token->is(\T_WHITESPACE)) {
                        continue;
                    }
                    if ($above && $token->is(\T_DOC_COMMENT)) {
                        $stacked[] = $folder.substr($file->getPathname(), \strlen($root)).':'.$token->line;
                    }
                    $above = $token->is(\T_DOC_COMMENT);
                }
            }
        }

        self::assertGreaterThan(3_000, $read, 'the scan has stopped reading the sources');
        self::assertSame([], $stacked, 'A docblock sits above another: merge the two, or put the first one back above what it describes.');
    }
}
