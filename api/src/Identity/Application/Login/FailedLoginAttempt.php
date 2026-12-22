<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Login;

use Symfony\Component\Uid\Uuid;

/**
 * Never the address typed: an account is named by its id, and an address no account holds is nobody's to keep.
 *
 * @param bool $wrongCredential true only when a credential was compared and did not match — a password, or the
 *                              second factor's code, which is the other half of the same login; a refusal for
 *                              another reason (locked, disabled, throttled, unknown account) is recorded but never counted
 */
final readonly class FailedLoginAttempt
{
    public function __construct(
        public ?Uuid $userId,
        public string $reason,
        public bool $wrongCredential,
    ) {
    }
}
