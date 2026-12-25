<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Passkey;

use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\PasskeyRepository;

/**
 * The account's passkeys that can answer: at the address the request came to, which a ceremony asks for, or at any the
 * installation answers at, which is a way into the account all the same. One made on a name the installation has left
 * still counts for asking a second factor (`SecondFactors`), or the password alone would open the account, but never as a
 * factor its holder can give.
 */
final readonly class WorkingPasskeys
{
    public function __construct(private PasskeyRepository $passkeys, private PasskeyHost $host)
    {
    }

    /** @return list<Passkey> those the browser can use at this address, oldest first */
    public function here(User $user): array
    {
        return array_values(array_filter($this->passkeys->ofUser($user), fn (Passkey $passkey): bool => $this->host->madeHere($passkey->getHost())));
    }

    /** @return list<Passkey> those that work at one of the installation's addresses, oldest first */
    public function anywhere(User $user): array
    {
        return array_values(array_filter($this->passkeys->ofUser($user), fn (Passkey $passkey): bool => null !== $this->host->addressOf($passkey->getHost())));
    }

    /** Whether, this one gone, the account would hold passkeys and none that works anywhere. */
    public function leavesNoneThatWorks(User $user, ?Passkey $gone = null): bool
    {
        $without = static fn (Passkey $passkey): bool => null === $gone || !$passkey->getId()->equals($gone->getId());

        return array_any($this->passkeys->ofUser($user), $without) && !array_any($this->anywhere($user), $without);
    }
}
