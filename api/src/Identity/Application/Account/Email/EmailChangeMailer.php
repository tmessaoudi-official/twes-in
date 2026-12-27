<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

/** The port the address asked for is written to through; one adapter, Symfony Mailer over the configured DSN. */
interface EmailChangeMailer
{
    public function sendCode(EmailChangeCodeMail $mail): void;

    /** To an address that already has an account: whoever reads that mailbox is told, and nobody else. */
    public function sendTaken(string $to, string $locale): void;
}
