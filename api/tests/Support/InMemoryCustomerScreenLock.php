<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Identity\Application\CustomerScreen\CustomerScreenLock;
use Symfony\Component\Uid\Uuid;

final class InMemoryCustomerScreenLock implements CustomerScreenLock
{
    /** @var array{Uuid, Uuid}|null who is held, and on which company's screen */
    private ?array $held = null;

    public function lock(Uuid $userId, Uuid $companyId): void
    {
        $this->held = [$userId, $companyId];
    }

    public function lockedFor(Uuid $userId): ?Uuid
    {
        return null !== $this->held && $this->held[0]->equals($userId) ? $this->held[1] : null;
    }

    public function release(): void
    {
        $this->held = null;
    }
}
