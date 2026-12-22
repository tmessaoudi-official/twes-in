<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Service;

/**
 * Whether the database can hold what was written: PostgreSQL keeps no NUL character in a text or a JSON value, which a
 * JSON request may write as `\u0000` and an address as `%00`, and no bytes that are not UTF-8. Such a value fails the
 * query, or is cut short at that character without a word, so it is refused where it was written.
 */
final class StorableText
{
    public static function holds(string $value): bool
    {
        return !str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8');
    }

    /**
     * Where the first value that cannot be held sits, as a violation names a field: `name`, `customFields.note`,
     * `lines[0][note]`; the empty path is the value given itself, or a key of its own. Null when all of it can be held.
     */
    public static function firstRefused(mixed $value, string $path = ''): ?string
    {
        if (\is_string($value)) {
            return self::holds($value) ? null : $path;
        }
        if (!\is_array($value)) {
            return null;
        }
        $isList = array_is_list($value);
        foreach ($value as $key => $one) {
            if (!self::holds((string) $key)) {
                return $path;
            }
            $refused = self::firstRefused($one, match (true) {
                '' === $path => (string) $key,
                $isList, str_ends_with($path, ']') => $path.'['.$key.']',
                default => $path.'.'.$key,
            });
            if (null !== $refused) {
                return $refused;
            }
        }

        return null;
    }
}
