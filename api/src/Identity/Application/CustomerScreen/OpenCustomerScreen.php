<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\CustomerScreen;

use App\Identity\Application\StepUp\StepUpProofs;
use Symfony\Component\Uid\Uuid;

/**
 * Turns the screen to the customer: holds the clerk's sign-in on it and spends any proof given before, since leaving
 * takes one given after.
 */
final readonly class OpenCustomerScreen
{
    public function __construct(private StepUpProofs $proofs, private CustomerScreenLock $lock)
    {
    }

    public function handle(Uuid $userId, Uuid $companyId): void
    {
        $this->proofs->forget();
        $this->lock->lock($userId, $companyId);
    }
}
