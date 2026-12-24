<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Service\XmlText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a typed text keeps on its way into an XML file, and what no XML parser would read there. */
final class XmlTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function writings(): iterable
    {
        yield 'a soft line break pasted from a slide parts the words' => ["Pose\u{000B}et réglage", 'Pose et réglage'];
        yield 'a page break parts the words' => ["Pose\u{000C}et réglage", 'Pose et réglage'];
        yield 'a character nobody sees is dropped' => ["Po\u{0007}se\u{001F}\u{FFFE}\u{FFFF}", 'Pose'];
        yield 'lines and tabs are legal and stay' => ["Pose\n\tet réglage\r\n", "Pose\n\tet réglage\r\n"];
        yield 'letters, marks and signs of any script stay' => ["تركيب \u{200F}« 5 € » 🔧", "تركيب \u{200F}« 5 € » 🔧"];
    }

    #[DataProvider('writings')]
    public function testATextKeepsWhatXmlCanHold(string $typed, string $written): void
    {
        self::assertSame($written, XmlText::of($typed));
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->appendChild($document->createElement('t'))->appendChild($document->createTextNode(XmlText::of($typed)));
        $xml = $document->saveXML();
        self::assertIsString($xml);
        self::assertTrue(new \DOMDocument()->loadXML($xml), 'a parser reads it back');
    }
}
