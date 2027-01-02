<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Recurring\Domain\ValueObject;

/** Why a run stopped a recurring invoice: what a person puts right before taking it up again. */
enum StopCause: string
{
    /** The invoice it copied was deleted. */
    case Gone = 'gone';
    /** The draft it copies was abandoned: a sale that no longer happens. */
    case Cancelled = 'cancelled';
    /** The invoice it copies is refused as it stands: duplicating it by hand says why. */
    case Refused = 'refused';

    /** @return non-empty-list<string> */
    public static function values(): array
    {
        return \array_map(static fn (self $cause): string => $cause->value, self::cases());
    }
}
