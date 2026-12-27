<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\HeldLocks;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * A row lock, or an advisory one held until the transaction ends, is let go as soon as its statement is over when no
 * transaction is open: it holds nothing, and two people write over each other without a word. Doctrine refuses its own
 * locks there and says nothing of one written in SQL, so every statement of every connection passes here.
 */
final readonly class LocksHeldInATransaction implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new LockGuardedDriver($driver);
    }
}
