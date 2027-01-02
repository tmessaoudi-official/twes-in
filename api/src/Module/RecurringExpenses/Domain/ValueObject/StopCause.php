<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\RecurringExpenses\Domain\ValueObject;

/** Why a run stopped a recurring expense: the part of its model a new expense may no longer say, for a person to put right. */
enum StopCause: string
{
    /** The expense it copied was deleted. */
    case Gone = 'gone';
    /** Its vendor is not one a new expense names: switched off, or Vendors is. */
    case Vendor = 'vendor';
    /** Its category is switched off. */
    case Category = 'category';
    /** One of its taxes is switched off. */
    case Tax = 'tax';
    /** The expense it copies is refused as it stands, for something else. */
    case Refused = 'refused';

    /** @return non-empty-list<string> */
    public static function values(): array
    {
        return \array_map(static fn (self $cause): string => $cause->value, self::cases());
    }
}
