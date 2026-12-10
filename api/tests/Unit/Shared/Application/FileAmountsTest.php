<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application;

use App\Shared\Application\Spreadsheet\FileAmounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileAmountsTest extends TestCase
{
    /** @return iterable<string, array{int, ?string, string}> the currency's decimals, the amount as stored, as written */
    public static function amounts(): iterable
    {
        yield 'a euro amount stored with three decimals is written with two' => [2, '12.500', '12.50'];
        yield 'a dinar amount keeps its three' => [3, '12.5', '12.500'];
        yield 'a yen amount has none' => [0, '1200.000', '1200'];
        yield 'a negative amount keeps its sign' => [2, '-7.500', '-7.50'];
        yield 'a zero is the currency’s zero' => [2, '0', '0.00'];
        yield 'a negative zero is zero' => [3, '-0.000', '0.000'];
        yield 'a whole amount gains its decimals' => [2, '15', '15.00'];
        yield 'no amount is an empty cell' => [2, null, ''];
        yield 'an amount kept as nothing is an empty cell too' => [2, '', ''];
        // A file says what was stored: a figure with more decimals than its currency is written whole, never rounded.
        yield 'a figure finer than the currency is written as stored' => [2, '12.345', '12.345'];
        yield 'and with its trailing zeros dropped down to the currency' => [2, '12.3450', '12.345'];
    }

    #[DataProvider('amounts')]
    public function testAnAmountIsWrittenAtTheCurrencysDecimalsAndNeverRounded(int $scale, ?string $stored, string $written): void
    {
        self::assertSame($written, new FileAmounts($scale)->written($stored));
    }

    public function testARowWithNoTaxSaysItsZero(): void
    {
        self::assertSame(['0.00', '0.000'], [new FileAmounts(2)->zero(), new FileAmounts(3)->zero()]);
    }
}
