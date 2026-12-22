<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Mail;

use App\Shared\Application\Telling\AccountMail;

/** A mail to an account the worker gave up on, to tell the operators of (routed async in messenger.yaml). */
final readonly class UnsentMail
{
    public function __construct(public string $accountId, public AccountMail $mail)
    {
    }
}
