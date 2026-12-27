<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Service\AmountInWords;
use App\Shared\Domain\ValueObject\Currency\CurrencyWords;
use App\Tests\Support\ShippedCurrencyWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmountInWordsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function amounts(): iterable
    {
        yield 'dinars and millimes' => ['1234.578', 'TND', 'fr', 'mille deux cent trente-quatre dinars et cinq cent soixante-dix-huit millimes'];
        yield 'whole dinars leave the millimes out' => ['21.000', 'TND', 'fr', 'vingt et un dinars'];
        yield 'a single dinar is singular' => ['1.001', 'TND', 'fr', 'un dinar et un millime'];
        yield 'under a dinar says zero' => ['0.500', 'TND', 'fr', 'zéro dinar et cinq cents millimes'];
        yield 'zero says zero' => ['0.000', 'TND', 'fr', 'zéro dinar'];
        yield 'quatre-vingts takes its s only at the end' => ['80.000', 'TND', 'fr', 'quatre-vingts dinars'];
        yield 'quatre-vingt followed by a number has none' => ['81.080', 'TND', 'fr', 'quatre-vingt-un dinars et quatre-vingts millimes'];
        yield 'soixante et onze' => ['71.000', 'TND', 'fr', 'soixante et onze dinars'];
        yield 'quatre-vingt-dix-sept' => ['97.000', 'TND', 'fr', 'quatre-vingt-dix-sept dinars'];
        yield 'cent alone and cents at the end' => ['100.000', 'TND', 'fr', 'cent dinars'];
        yield 'deux cents' => ['200.000', 'TND', 'fr', 'deux cents dinars'];
        yield 'deux cent trois has no s' => ['203.000', 'TND', 'fr', 'deux cent trois dinars'];
        yield 'mille is invariable' => ['2000.000', 'TND', 'fr', 'deux mille dinars'];
        yield 'mille alone is not un mille' => ['1000.000', 'TND', 'fr', 'mille dinars'];
        yield 'deux cent mille has no s before mille' => ['200000.000', 'TND', 'fr', 'deux cent mille dinars'];
        yield 'un million' => ['1000000.000', 'TND', 'fr', 'un million de dinars'];
        yield 'millions agree and take de' => ['2500000.000', 'TND', 'fr', 'deux millions cinq cent mille dinars'];
        yield 'a round million count takes de' => ['3000000.000', 'TND', 'fr', 'trois millions de dinars'];
        yield 'a million euros elides de' => ['1000000.00', 'EUR', 'fr', 'un million d’euros'];
        yield 'millions of euros elide de' => ['2000000.00', 'EUR', 'fr', 'deux millions d’euros'];
        yield 'a milliard of euros elides de' => ['1000000000.00', 'EUR', 'fr', 'un milliard d’euros'];
        yield 'a million euros and centimes' => ['1000000.12', 'EUR', 'fr', 'un million d’euros et douze centimes'];
        yield 'a million dollars' => ['1000000.00', 'USD', 'fr', 'un million de dollars'];
        yield 'euros and centimes' => ['12.34', 'EUR', 'fr', 'douze euros et trente-quatre centimes'];
        yield 'english' => ['1234.578', 'TND', 'en', 'one thousand two hundred thirty-four dinars and five hundred seventy-eight millimes'];
        yield 'english singular' => ['1.010', 'TND', 'en', 'one dinar and ten millimes'];
        yield 'a negative amount is read as its absolute value' => ['-12.000', 'TND', 'fr', 'douze dinars'];
        yield 'a currency it has no words for' => ['12.000', 'XXX', 'fr', null];
        yield 'a language it has no words for' => ['12.000', 'TND', 'de', null];
        yield 'arabic dinars and millimes' => ['1234.578', 'TND', 'ar', 'ألف ومائتان وأربعة وثلاثون دينارا وخمسمائة وثمانية وسبعون مليما'];
        yield 'arabic one says its noun first' => ['1.001', 'TND', 'ar', 'دينار واحد ومليم واحد'];
        yield 'arabic two is the dual alone' => ['2.002', 'TND', 'ar', 'ديناران ومليمان'];
        yield 'arabic three to ten count the plural' => ['3.010', 'TND', 'ar', 'ثلاثة دنانير وعشرة مليمات'];
        yield 'arabic eleven and more count the accusative singular' => ['11.012', 'TND', 'ar', 'أحد عشر دينارا واثنا عشر مليما'];
        yield 'arabic units come before tens' => ['21.000', 'TND', 'ar', 'واحد وعشرون دينارا'];
        yield 'arabic a round hundred counts the singular' => ['100.000', 'TND', 'ar', 'مائة دينار'];
        yield 'arabic two hundred loses its nun before the noun' => ['200.000', 'TND', 'ar', 'مائتا دينار'];
        yield 'arabic one after a hundred is said with its noun again' => ['101.000', 'TND', 'ar', 'مائة دينار ودينار'];
        yield 'arabic two after a hundred is the dual again' => ['102.000', 'TND', 'ar', 'مائة دينار وديناران'];
        yield 'arabic a hundred and three' => ['103.000', 'TND', 'ar', 'مائة وثلاثة دنانير'];
        yield 'arabic a hundred and eleven' => ['111.000', 'TND', 'ar', 'مائة وأحد عشر دينارا'];
        yield 'arabic a thousand' => ['1000.000', 'TND', 'ar', 'ألف دينار'];
        yield 'arabic two thousand before the noun' => ['2000.000', 'TND', 'ar', 'ألفا دينار'];
        yield 'arabic thousands three to ten' => ['3000.000', 'TND', 'ar', 'ثلاثة آلاف دينار'];
        yield 'arabic eleven thousand before the noun' => ['11000.000', 'TND', 'ar', 'أحد عشر ألف دينار'];
        yield 'arabic eleven thousand and more' => ['11250.000', 'TND', 'ar', 'أحد عشر ألفا ومائتان وخمسون دينارا'];
        yield 'arabic two hundred thousand' => ['200000.000', 'TND', 'ar', 'مائتا ألف دينار'];
        yield 'arabic a hundred and one thousand' => ['101000.000', 'TND', 'ar', 'مائة ألف وألف دينار'];
        yield 'arabic twelve hundred before the noun' => ['1200.000', 'TND', 'ar', 'ألف ومائتا دينار'];
        yield 'arabic a million' => ['1000000.000', 'TND', 'ar', 'مليون دينار'];
        yield 'arabic millions and thousands' => ['2500000.000', 'TND', 'ar', 'مليونان وخمسمائة ألف دينار'];
        yield 'arabic millions three to ten' => ['3000000.000', 'TND', 'ar', 'ثلاثة ملايين دينار'];
        yield 'arabic under a dinar says zero' => ['0.500', 'TND', 'ar', 'صفر دينار وخمسمائة مليم'];
        yield 'arabic zero' => ['0.000', 'TND', 'ar', 'صفر دينار'];
        yield 'arabic dollars and cents' => ['15.25', 'USD', 'ar', 'خمسة عشر دولارا وخمسة وعشرون سنتا'];
        yield 'arabic has no words for the euro yet' => ['12.00', 'EUR', 'ar', null];
        yield 'dirhams and centimes' => ['1234.56', 'MAD', 'fr', 'mille deux cent trente-quatre dirhams et cinquante-six centimes'];
        yield 'english dirhams' => ['1.01', 'MAD', 'en', 'one dirham and one centime'];
        yield 'arabic dirhams three to ten count the plural' => ['3.10', 'MAD', 'ar', 'ثلاثة دراهم وعشرة سنتيمات'];
        yield 'arabic dirhams eleven and more count the accusative singular' => ['11.12', 'MAD', 'ar', 'أحد عشر درهما واثنا عشر سنتيما'];
        yield 'arabic dirhams one and two' => ['2.01', 'MAD', 'ar', 'درهمان وسنتيم واحد'];
        yield 'an algerian dinar parts into a hundred centimes, not a thousand millimes' => ['80.50', 'DZD', 'fr', 'quatre-vingts dinars et cinquante centimes'];
        yield 'english algerian dinars' => ['1000.00', 'DZD', 'en', 'one thousand dinars'];
        yield 'arabic algerian dinars' => ['12.25', 'DZD', 'ar', 'اثنا عشر دينارا وخمسة وعشرون سنتيما'];
    }

    #[DataProvider('amounts')]
    public function testSpellsAnAmountOutInTheDocumentsLanguage(string $amount, string $currency, string $language, ?string $words): void
    {
        self::assertSame($words, AmountInWords::of($amount, ShippedCurrencyWords::catalogue()->of($currency), $language));
    }

    /** The nouns are data, so the grammar meets any a catalogue may bring: « de » elides before a vowel, not before a y. */
    public function testAMillionElidesDeBeforeAVowelOfTheNounOnly(): void
    {
        $words = static fn (string $one, string $several): CurrencyWords => new CurrencyWords('XXX', 0, ['fr' => ['unit' => [$one, $several], 'part' => ['', '']]]);

        self::assertSame('un million de yens', AmountInWords::of('1000000', $words('yen', 'yens'), 'fr'));
        self::assertSame('un million d’écus', AmountInWords::of('1000000', $words('écu', 'écus'), 'fr'));
    }

    /** A currency with no smaller part (the yen) has nothing after the comma to say, and never reads one as a whole. */
    public function testACurrencyWithoutASmallerPartSaysOnlyItsUnit(): void
    {
        $yen = new CurrencyWords('JPY', 0, ['en' => ['unit' => ['yen', 'yen'], 'part' => ['', '']]]);

        self::assertSame('twelve yen', AmountInWords::of('12.90', $yen, 'en'));
    }
}
