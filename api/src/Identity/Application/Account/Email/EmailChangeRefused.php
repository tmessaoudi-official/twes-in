<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

/** The address typed cannot be the account's new one, by the reason a screen words. */
final class EmailChangeRefused extends \DomainException
{
    public const string MALFORMED = 'invalid_email';
    public const string UNCHANGED = 'unchanged';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
