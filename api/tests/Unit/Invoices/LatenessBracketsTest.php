<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Invoices;

use App\Module\Invoices\Application\LatenessBrackets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One canon cuts lateness into brackets for the aged balance and the home alike: not due, one bracket up to each bound
 * in order, and the open one past the last.
 */
final class LatenessBracketsTest extends TestCase
{
    public function testEachBoundEndsABracketAndTheLastIsOpen(): void
    {
        self::assertSame([
            ['key' => 'not_due', 'low' => null, 'high' => 0, 'params' => []],
            ['key' => 'late_1', 'low' => 0, 'high' => 30, 'params' => ['from' => 1, 'to' => 30]],
            ['key' => 'late_2', 'low' => 30, 'high' => 60, 'params' => ['from' => 31, 'to' => 60]],
            ['key' => 'late_3', 'low' => 60, 'high' => 90, 'params' => ['from' => 61, 'to' => 90]],
            ['key' => 'late_last', 'low' => 90, 'high' => null, 'params' => ['after' => 90]],
        ], LatenessBrackets::of([30, 60, 90])->brackets);
    }

    public function testBoundsAreReadInOrderAndEqualOnesMakeOneBracketFewer(): void
    {
        self::assertSame(
            ['not_due', 'late_1', 'late_2', 'late_last'],
            array_column(LatenessBrackets::of([45, 15, 15])->brackets, 'key'),
        );
        self::assertSame(['from' => 16, 'to' => 45], LatenessBrackets::of([45, 15, 15])->brackets[2]['params']);
    }

    /** @return iterable<string, array{?int, string}> */
    public static function lateness(): iterable
    {
        yield 'no due day' => [null, 'not_due'];
        yield 'due in a week' => [-7, 'not_due'];
        yield 'due today' => [0, 'not_due'];
        yield 'a day late' => [1, 'late_1'];
        yield 'on the first bound' => [15, 'late_1'];
        yield 'past the first bound' => [16, 'late_2'];
        yield 'on the last bound' => [45, 'late_3'];
        yield 'past the last bound' => [46, 'late_last'];
    }

    #[DataProvider('lateness')]
    public function testAnInvoiceFallsInTheBracketItsDaysLatePutItIn(?int $daysLate, string $bracket): void
    {
        self::assertSame($bracket, LatenessBrackets::of([15, 30, 45])->bracketOf($daysLate));
    }
}
