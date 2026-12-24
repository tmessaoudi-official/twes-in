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
 * The account's passkeys that can answer now: those made on the name passkeys are bound to. One made on another name
 * still counts for asking a second factor (`SecondFactors`), or the password alone would open the account, but never as
 * a factor its holder can give.
 */
final readonly class WorkingPasskeys
{
    public function __construct(private PasskeyRepository $passkeys, private PasskeyHost $host)
    {
    }

    /** @return list<Passkey> oldest first */
    public function of(User $user): array
    {
        return array_values(array_filter($this->passkeys->ofUser($user), fn (Passkey $passkey): bool => $this->host->madeHere($passkey->getHost())));
    }

    /** Whether, this one gone, the account would hold passkeys and none that can answer. */
    public function leavesOnlyOthers(User $user, ?Passkey $gone = null): bool
    {
        $without = static fn (Passkey $passkey): bool => null === $gone || !$passkey->getId()->equals($gone->getId());

        return array_any($this->passkeys->ofUser($user), $without) && !array_any($this->of($user), $without);
    }
}
