<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Intl\JsonCurrencyWords;
use App\Tests\Support\ShippedCurrencyWords;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonCurrencyWordsTest extends TestCase
{
    /**
     * A company may keep its books in any ISO 4217 currency: one of the catalogue is worded, or says why not, in every
     * language a document prints in, and any other refuses the setting (AmountInWordsHasNouns). A preset's own currency
     * is one of the catalogue, as its companies start in it.
     */
    public function testEveryCurrencyHasItsWordsOrSaysWhyInEachLanguageDocumentsSpeak(): void
    {
        $catalogue = ShippedCurrencyWords::catalogue();
        $silent = [];
        foreach ($catalogue->currencies() as $currency) {
            $words = $catalogue->of($currency);
            self::assertNotNull($words);
            foreach (ShippedLanguages::catalogue()->documents() as $language) {
                if (null === $words->in($language) && null === $words->missingIn($language)) {
                    $silent[] = "$currency in $language";
                }
            }
        }
        self::assertSame([], $silent);

        $presets = ShippedFiscalPresets::presets();
        self::assertSame([], array_values(array_filter(\array_map(static fn (string $country): string => $presets->get($country)->currency, $presets->keys()), static fn (string $currency): bool => null === $catalogue->of($currency))));
    }

    /** A gap is a decision: the list only shortens, or grows with its reason and this line. */
    public function testTheOnlyGapIsTheEurosArabic(): void
    {
        $catalogue = ShippedCurrencyWords::catalogue();
        $gaps = [];
        foreach ($catalogue->currencies() as $currency) {
            foreach (ShippedLanguages::catalogue()->documents() as $language) {
                if (null !== $catalogue->of($currency)?->missingIn($language)) {
                    $gaps[] = "$currency $language";
                }
            }
        }
        self::assertSame(['EUR ar'], $gaps);
    }

    public function testItsDecimalsAreIso4217s(): void
    {
        $catalogue = ShippedCurrencyWords::catalogue();
        $digits = [];
        foreach ($catalogue->currencies() as $currency) {
            $digits[$currency] = $catalogue->of($currency)?->digits;
        }
        self::assertSame(['TND' => 3, 'EUR' => 2, 'USD' => 2, 'MAD' => 2, 'DZD' => 2], $digits);
        self::assertNull($catalogue->of('JPY'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenCatalogues(): iterable
    {
        $two = ['unit' => ['euro', 'euros'], 'part' => ['cent', 'cents']];
        $four = ['unit' => ['a', 'b', 'c', 'd'], 'part' => ['a', 'b', 'c', 'd']];
        $euro = ['fr' => $two, 'en' => $two, 'ar' => $four];
        $catalogue = static fn (array $currencies): string => json_encode(['currencies' => $currencies], \JSON_THROW_ON_ERROR);

        yield 'not JSON' => ['{', 'not JSON'];
        yield 'no currency' => [$catalogue([]), 'names no currency'];
        yield 'a currency ISO 4217 does not hold' => [$catalogue(['ZZZ' => $euro]), '"ZZZ", which is not an ISO 4217 currency'];
        yield 'a language left silent' => [$catalogue(['EUR' => ['fr' => $two, 'en' => $two]]), 'EUR in "ar" neither'];
        yield 'an empty reason' => [$catalogue(['EUR' => ['ar' => ['missing' => ' ']] + $euro]), 'EUR in "ar" neither'];
        yield 'an Arabic noun in two forms' => [$catalogue(['EUR' => ['ar' => $two] + $euro]), 'EUR in "ar" neither 4 forms'];
        yield 'an empty noun' => [$catalogue(['EUR' => ['fr' => ['unit' => ['euro', ''], 'part' => ['cent', 'cents']]] + $euro]), 'EUR in "fr" neither'];
        yield 'a language no grammar counts in' => [$catalogue(['EUR' => $euro + ['de' => $two]]), '"de", a language AmountInWords cannot count in'];
        yield 'no words in any language' => [$catalogue(['EUR' => ['fr' => ['missing' => 'x'], 'en' => ['missing' => 'x'], 'ar' => ['missing' => 'x']]]), 'EUR with no words in any language'];
    }

    #[DataProvider('brokenCatalogues')]
    public function testABrokenCatalogueStopsTheApplicationRatherThanPrintingAWrongSum(string $json, string $named): void
    {
        $file = tempnam(sys_get_temp_dir(), 'currencies');
        self::assertIsString($file);
        try {
            file_put_contents($file, $json);
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage($named);
            (new JsonCurrencyWords($file))->currencies();
        } finally {
            unlink($file);
        }
    }
}
