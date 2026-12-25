<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Passkey;

/** One address of the installation passkeys work at: the name they are bound to there, and the address to open. */
final readonly class PasskeyPlace
{
    public function __construct(public string $host, public string $address)
    {
    }
}
