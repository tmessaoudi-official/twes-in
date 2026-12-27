<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\HeldLocks;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Refuses a statement taking a lock that lives as long as its transaction while none is open. It counts the begins and
 * ends passing through it rather than asking PostgreSQL: under the tests every case runs inside a transaction of its
 * own, which would answer yes to every one of them.
 */
final class LockGuardedConnection extends AbstractConnectionMiddleware
{
    /** A row's lock in any of its four strengths, or an advisory one a transaction holds; a session's own is not one. */
    private const string LOCK = '/\bFOR\s+(?:NO\s+KEY\s+)?UPDATE\b|\bFOR\s+(?:KEY\s+)?SHARE\b|\bpg_(?:try_)?advisory_xact_lock(?:_shared)?\b/i';

    private bool $open = false;

    public function prepare(string $sql): Statement
    {
        $this->heldByATransaction($sql);

        return parent::prepare($sql);
    }

    public function query(string $sql): Result
    {
        $this->heldByATransaction($sql);

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        $this->heldByATransaction($sql);

        return parent::exec($sql);
    }

    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->open = true;
    }

    /** A commit the database refuses ends the transaction all the same, whatever is thrown. */
    public function commit(): void
    {
        $this->open = false;
        parent::commit();
    }

    public function rollBack(): void
    {
        $this->open = false;
        parent::rollBack();
    }

    private function heldByATransaction(string $sql): void
    {
        if (!$this->open && 1 === preg_match(self::LOCK, $sql)) {
            throw new \LogicException('A lock is taken inside the transaction that relies on it: outside one it is let go at once and holds nothing.');
        }
    }
}
