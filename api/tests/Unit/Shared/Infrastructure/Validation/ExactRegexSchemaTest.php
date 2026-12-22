<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Validation;

use ApiPlatform\Metadata\ApiProperty;
use App\Shared\Infrastructure\Validation\ExactRegexSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/** A pattern held to its very end is published as one that is not: the contract's own anchors already say it. */
final class ExactRegexSchemaTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, string>}> */
    public static function patterns(): iterable
    {
        yield 'the end held' => ['/^[A-Z]{2,3}$/D', ['pattern' => '^([A-Z]{2,3})$']];
        yield 'its characters read whole too' => ['#^[a-z/]+$#uD', ['pattern' => '^([a-z/]+)$']];
        yield 'one with no flag is left to API Platform' => ['/^[A-Z]{2,3}$/', []];
        yield 'one whose flag a contract cannot say is left out' => ['/^[a-z]+$/iD', []];
    }

    /** @param array<string, string> $published */
    #[DataProvider('patterns')]
    public function testAPatternHeldToItsEndIsPublished(string $pattern, array $published): void
    {
        self::assertSame($published, new ExactRegexSchema()->create(new Regex($pattern), new ApiProperty()));
    }

    public function testOnlyAPatternIsRead(): void
    {
        self::assertFalse(new ExactRegexSchema()->supports(new NotBlank(), new ApiProperty()));
        self::assertTrue(new ExactRegexSchema()->supports(new Regex('/^a$/D'), new ApiProperty()));
    }
}
