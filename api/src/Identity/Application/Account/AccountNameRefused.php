<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

/** A name an account cannot take, for the reason named. */
final class AccountNameRefused extends \DomainException
{
    public const string MISSING = 'value_required';
    public const string TOO_LONG = 'too_long';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MISSING === $reason ? 'Write a name.' : 'That name is longer than one can be.');
    }
}
