<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

/** The constraints a source file writes on one property: what one of them leaves through, another beside it may refuse. */
final class AttributesOfAProperty
{
    /**
     * A constraint nested in a list of others names them on its own line; an attribute sits among its property's.
     *
     * @param list<string> $lines a source file's
     */
    public static function around(array $lines, int $at): string
    {
        $is = static fn (int $i): bool => str_starts_with(trim($lines[$i] ?? ''), '#[');
        if (!$is($at)) {
            return $lines[$at] ?? '';
        }
        $from = $at;
        while ($is($from - 1)) {
            --$from;
        }
        $to = $at;
        while ($is($to + 1)) {
            ++$to;
        }

        return implode("\n", \array_slice($lines, $from, $to - $from + 1));
    }
}
