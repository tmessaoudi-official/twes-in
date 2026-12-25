<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa;

/**
 * Removing it would leave the account asked for a passkey at its next sign-in with only ones made on a name the
 * installation has left, which cannot answer: those are removed first, or one that works added.
 */
final class PasskeysElsewhere extends \RuntimeException
{
}
