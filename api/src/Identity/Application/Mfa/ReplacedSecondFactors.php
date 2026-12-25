<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa;

/** What a replacement took away from an account and what its next sign-in then asks, for the person running it to read. */
final readonly class ReplacedSecondFactors
{
    public function __construct(
        public bool $authenticator,
        public int $recoveryCodes,
        public int $passkeys,
        /** Left in place, and asked for at the next sign-in. */
        public int $passkeysKept,
        /** Of those kept, the ones that work at one of the installation's addresses: the others answer nowhere. */
        public int $passkeysThatWork,
        /** Whether the account must carry a second factor, so sets one up where none is left. */
        public bool $required,
    ) {
    }

    public function nothing(): bool
    {
        return !$this->authenticator && 0 === $this->recoveryCodes && 0 === $this->passkeys;
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys(array_filter([
            'authenticator' => $this->authenticator,
            'recovery_codes' => $this->recoveryCodes > 0,
            'passkeys' => $this->passkeys > 0,
        ]));
    }
}
