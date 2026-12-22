<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Records that sit under one another, whose links are changed one request at a time: two moves at the same moment each
 * read a tree the other is about to change, and would leave two records under each other. No row's lock holds that,
 * since each move writes its own row, so a company's tree has one lock, taken before any row of it is written.
 */
final class HeldTree
{
    /** Holds the company's tree of that table until the transaction ends. */
    public static function hold(Connection $connection, string $table, Uuid $companyId): void
    {
        $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['tree:'.$table.':'.$companyId->toRfc4122()]);
    }

    /**
     * Reads a record and every one above it again, once the tree is held: what this request read before it was may have
     * moved since.
     *
     * @template T of object
     *
     * @param T               $record
     * @param \Closure(T): ?T $above
     */
    public static function readAgain(EntityManagerInterface $entityManager, object $record, \Closure $above): void
    {
        $read = [];
        for ($at = $record; null !== $at && !isset($read[spl_object_id($at)]); $at = $above($at)) {
            $read[spl_object_id($at)] = true;
            $entityManager->refresh($at);
        }
    }
}
