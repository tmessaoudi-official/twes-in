<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\ApiPlatform\Output;

use ApiPlatform\Metadata\ApiProperty;

/**
 * The second-factor state the SPA needs to decide what to show: whether this account has one, and whether any
 * company it belongs to insists on one. `required && !enrolled` is the interstitial. `totp` and `passkeys` say which
 * factors it has, so the page offers what applies: replacing recovery codes takes an authenticator code, for one.
 */
final readonly class MeMfa
{
    public function __construct(
        #[ApiProperty(required: true)] public bool $enrolled,
        #[ApiProperty(required: true)] public bool $required,
        #[ApiProperty(required: true)] public bool $totp = false,
        #[ApiProperty(required: true)] public int $passkeys = 0,
        /** The unspent recovery codes: the screen asks for new ones before the last goes. */
        #[ApiProperty(required: true)] public int $recoveryCodes = 0,
        /** Whether its owner lets a passkey alone sign the account in. */
        #[ApiProperty(required: true)] public bool $passkeySignIn = false,
        /** Whether the installation lets anyone do so: the switch is offered only then. */
        #[ApiProperty(required: true)] public bool $passkeySignInAllowed = false,
        /** Those of them that work at the address asked at: each address of the installation has its own. */
        #[ApiProperty(required: true)] public int $passkeysHere = 0,
        /** Those made for a name the installation has left, which work nowhere any more: its owner adds one again. */
        #[ApiProperty(required: true)] public int $passkeysGone = 0,
    ) {
    }
}
