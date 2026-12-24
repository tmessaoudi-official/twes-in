<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Session;

/** What a person did that ended every session of their account, this one too, and for a deletion when it is final. */
final readonly class SessionEnd
{
    public const string PASSWORD_CHANGED = 'password_changed';
    public const string ACCOUNT_DELETION = 'account_deletion';

    public function __construct(public string $done, public ?\DateTimeImmutable $finalAt = null)
    {
    }
}
