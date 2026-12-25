<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Passkey;

/**
 * The account's passkeys were made for another address of the installation: they work there and not at this one, which
 * its holder is told rather than that a passkey was refused.
 */
final class PasskeysOfAnotherAddress extends \RuntimeException
{
}
