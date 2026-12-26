<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * A test writing through a repository or the entity manager itself does so inside a transaction, as every use case does:
 * what the write names is held until it is stored, and a lock taken outside one is refused (`LocksHeldInATransaction`).
 */
trait WritesInATransaction
{
    /** @param \Closure(): void $write */
    protected static function inATransaction(\Closure $write): void
    {
        static::getContainer()->get(Connection::class)->transactional(static function () use ($write): void {
            $write();
        });
    }
}
