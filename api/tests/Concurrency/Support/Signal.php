<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/**
 * What one racer tells another, so the order a race needs comes from what each has done and never from how loaded the
 * machine is: a session advisory lock its racer holds from the moment it is raised until it is lowered or the racer ends.
 */
final class Signal
{
    /** The class id of every signal; the race draws the object id, so two races never read each other's. */
    private const int CLASS_ID = 717704;
    /** Past this the other racer never did what was waited for, and the race fails rather than hang. */
    private const float WITHIN = 30.0;

    /** A signal of this race's own, handed to its racers as an argument; the one after it is this race's too. */
    public static function draw(): int
    {
        return 2 * random_int(1, 1_000_000_000);
    }

    public static function raise(Connection $connection, int $signal): void
    {
        $connection->executeQuery('SELECT pg_advisory_lock(?, ?)', [self::CLASS_ID, $signal]);
    }

    public static function await(Connection $connection, int $signal): void
    {
        self::until(static fn (): bool => self::raised($connection, $signal), 'The other racer never raised its signal.');
    }

    public static function awaitLowered(Connection $connection, int $signal): void
    {
        self::until(static fn (): bool => !self::raised($connection, $signal), 'The other racer never ended.');
    }

    /** Until another racer waits for a lock: it cannot go on before this one's transaction ends. */
    public static function awaitAnotherBlocked(Connection $connection): void
    {
        self::until(static fn (): bool => self::anotherBlocked($connection), 'The other racer never waited for a lock.');
    }

    /** Until another racer waits for a lock, or has done all it does without waiting and said so by the signal after its own. */
    public static function awaitAnotherBlockedOrDone(Connection $connection, int $signal): void
    {
        self::until(static fn (): bool => self::anotherBlocked($connection) || self::raised($connection, $signal + 1), 'The second racer neither waited nor ended.');
    }

    /**
     * Two acts that overlap in one order. Racer 0 acts in a unit of work it commits only once racer 1, which acts as soon
     * as racer 0 has, either waits for what racer 0 holds or is done without waiting.
     */
    public static function overlapping(TestContainer $container, int $index, int $signal, callable $first, callable $second): mixed
    {
        $connection = $container->get('doctrine.dbal.default_connection');
        if (0 === $index) {
            return $container->get(Transactions::class)->run(static function () use ($connection, $signal, $first): mixed {
                $done = $first();
                self::raise($connection, $signal);
                self::awaitAnotherBlockedOrDone($connection, $signal);

                return $done;
            });
        }
        self::await($connection, $signal);
        try {
            return $second();
        } finally {
            // Held until racer 0 has gone, or it could end between two of its looks.
            self::raise($connection, $signal + 1);
            self::awaitLowered($connection, $signal);
        }
    }

    private static function raised(Connection $connection, int $signal): bool
    {
        return 0 < Rows::int($connection->fetchOne(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND classid = ? AND objid = ? AND objsubid = 2 AND granted
               AND database = (SELECT oid FROM pg_database WHERE datname = current_database())",
            [self::CLASS_ID, $signal],
        ));
    }

    private static function anotherBlocked(Connection $connection): bool
    {
        return 0 < Rows::int($connection->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'"));
    }

    /** @param callable(): bool $holds */
    private static function until(callable $holds, string $otherwise): void
    {
        $deadline = microtime(true) + self::WITHIN;
        while (!$holds()) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException($otherwise);
            }
            usleep(10_000);
        }
    }
}
