<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Service\StorableText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorableTextTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function written(): iterable
    {
        yield 'a text, its accents, its lines' => ["Société\nأ", null];
        yield 'a text naming the character' => ['\\u0000', null];
        yield 'numbers and nothing' => [['a' => 12, 'b' => null, 'c' => [true]], null];
        yield 'the value itself' => ["a\0b", ''];
        yield 'bytes that are no text' => ["\xE9", ''];
        yield 'a field' => [['name' => "a\0"], 'name'];
        yield 'a field of a field' => [['customFields' => ['note' => "a\0"]], 'customFields.note'];
        yield 'one of a list' => [['ids' => ['a', "b\0"]], 'ids[1]'];
        yield 'a field of a line' => [['lines' => [['note' => 'a'], ['note' => "b\0"]]], 'lines[1][note]'];
        yield 'a key' => [['customFields' => ["a\0b" => 1]], 'customFields'];
    }

    #[DataProvider('written')]
    public function testWhereAValueThatCannotBeHeldSits(mixed $value, ?string $path): void
    {
        self::assertSame($path, StorableText::firstRefused($value));
    }
}
