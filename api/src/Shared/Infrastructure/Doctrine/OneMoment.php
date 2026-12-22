<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;

/**
 * Reads made one after another that all see the database as the first of them found it: a file read a page at a time
 * from a list others are working on holds each row once, where a row added or removed between two pages would shift the
 * next one and write a row twice, or none. The work reads: writing over what someone else changed meanwhile fails.
 */
final readonly class OneMoment
{
    public function __construct(private Connection $connection, private CommittedWork $work)
    {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $reading
     *
     * @return T
     */
    public function read(\Closure $reading): mixed
    {
        if ($this->work->open()) {
            throw new \LogicException('Reads of one moment begin their own transaction: one already begun keeps the level it began with.');
        }
        $before = $this->connection->getTransactionIsolation();
        // The level is the session's, taken by the transactions begun after it, and put back however the reads end.
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
        try {
            return $this->connection->transactional($reading);
        } finally {
            $this->connection->setTransactionIsolation($before);
        }
    }
}
