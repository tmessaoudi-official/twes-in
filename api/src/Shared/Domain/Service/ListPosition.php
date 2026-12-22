<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Service;

use App\Shared\Domain\ValueObject\Refusal;

/** Where a company places a row of a short list it orders itself, a tax, a unit, a field of its own: one range for them all. */
final class ListPosition
{
    public const int MAX = 10_000;

    /** What a typed position is refused for, null when it stands: one kept from before the range is judged only once it changes. */
    public static function refusal(int $typed, ?int $held = null): ?Refusal
    {
        if ($typed === $held || ($typed >= 0 && $typed <= self::MAX)) {
            return null;
        }

        return new Refusal('whole_number_between', \sprintf('A position from 0 to %d.', self::MAX), ['min' => 0, 'max' => self::MAX]);
    }
}
