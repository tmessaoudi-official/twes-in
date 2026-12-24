<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Service;

/**
 * A text as an XML 1.0 file can hold it. A paste from a slide or a till brings control characters nobody sees, which XML
 * allows nowhere, not even escaped: one in a name or a line makes the whole file unreadable to whoever receives it, and
 * an issued document keeps the text it was typed with, so it is the file that does without them. The two that break a
 * line or a page part the words with a space; the others are left out.
 */
final class XmlText
{
    public static function of(string $value): string
    {
        return (string) preg_replace(['/[\x0B\x0C]/u', '/[^\x09\x0A\x0D\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u'], [' ', ''], $value);
    }
}
