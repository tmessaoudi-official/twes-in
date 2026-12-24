<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every text the API writes into an XML file goes through `XmlText`: the DOM escapes a bracket but writes a control
 * character as it is, and one in a typed name makes the whole file unreadable to whoever receives it.
 */
final class XmlTextNodesTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src';

    public function testEveryTextNodeIsWrittenThroughXmlText(): void
    {
        $through = 0;
        $raw = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $through += substr_count($code, 'createTextNode(XmlText::of(');
            if (1 === preg_match('/createTextNode\((?!XmlText::of\()|createCDATASection\(|new \\\\?(DOMText|XMLWriter)\b|createElement(NS)?\([^()]*,\s*\$(text|value)/', $code)) {
                $raw[] = substr($file->getPathname(), \strlen(self::SRC) + 1);
            }
        }

        self::assertGreaterThanOrEqual(2, $through, 'the writers were found: a wrong directory finds none and passes');
        self::assertSame([], $raw, 'these files write a text into XML as it was typed: write it through XmlText::of()');
    }
}
