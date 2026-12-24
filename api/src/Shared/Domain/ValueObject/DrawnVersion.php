<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/**
 * The version a row found by its address starts at, where a reset deletes the row and the next value makes another at the
 * same address: started at 1 each time, the new row would answer to the version a page read of the former one. Drawn, the
 * two never meet, and there is room above it for every change to come. 0 stays what « nothing stored » is read as.
 */
final class DrawnVersion
{
    private const int LAST = 1_000_000_000;

    public static function first(): int
    {
        return random_int(1, self::LAST);
    }
}
