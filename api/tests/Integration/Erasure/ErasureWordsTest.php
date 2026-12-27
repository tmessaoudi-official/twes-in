<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Erasure;

use App\Erasure\Application\ErasureCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the page says of each part holds what the API counts under it: a word counted and never said would erase records
 * no preview announced, and a word said and never counted would draw an empty place.
 */
final class ErasureWordsTest extends KernelTestCase
{
    private const string WEB = __DIR__.'/../../../../web/';

    #[DataProvider('languages')]
    public function testEachPartSaysEveryWordItIsCountedUnder(string $language): void
    {
        $catalogue = static::getContainer()->get(ErasureCatalogue::class);
        $page = self::parts("data-erasure/$language");
        $banner = self::parts($language);

        foreach (ErasureCatalogue::PARTS as $part) {
            self::assertNotSame('', self::said($banner, $part, 'inline'));
            foreach (['title', 'effect'] as $word) {
                self::assertNotSame('', self::said($page, $part, $word));
            }
            foreach (['count', 'short'] as $sentence) {
                preg_match_all('/\{\{(\w+)\}\}|\{(\w+), plural,/', self::said($page, $part, $sentence), $filled);
                self::assertEqualsCanonicalizing($catalogue->countedIn($part), array_values(array_unique(array_filter([...$filled[1], ...$filled[2]]))), "$language, $part: $sentence");
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        foreach (['fr', 'en', 'ar'] as $language) {
            yield $language => [$language];
        }
    }

    public function testThePageOffersThePartsTheApiErasesInItsOrder(): void
    {
        $source = file_get_contents(self::WEB.'src/app/data-erasure/data-erasure-api.ts');
        self::assertIsString($source);
        self::assertSame(1, preg_match('/ERASURE_PARTS = \[([^\]]*)\]/', $source, $offered));
        preg_match_all("/'(\w+)'/", $offered[1] ?? '', $parts);

        self::assertSame(ErasureCatalogue::PARTS, $parts[1]);
    }

    /** @return array<mixed> */
    private static function parts(string $file): array
    {
        $texts = json_decode((string) file_get_contents(self::WEB."public/i18n/$file.json"), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertIsArray($texts['data_erasure'] ?? null);
        self::assertIsArray($texts['data_erasure']['parts'] ?? null);

        return $texts['data_erasure']['parts'];
    }

    /** @param array<mixed> $parts */
    private static function said(array $parts, string $part, string $word): string
    {
        $said = $parts[$part] ?? null;
        self::assertIsArray($said, $part);
        self::assertIsString($said[$word] ?? null, "$part.$word");

        return $said[$word];
    }
}
