<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Telling;

/**
 * A queued mail to somebody who holds an account. Its reader cannot know it never left: when the worker gives up sending
 * it, the operators are told whose it was. A mail to an address no account is known to hold is no such mail.
 */
interface MailsAnAccount
{
    /** The id of the account it is mailed to. */
    public function mailedAccount(): string;

    public function accountMail(): AccountMail;
}
