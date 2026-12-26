<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A lock written in SQL is refused outside a transaction, as Doctrine refuses its own there: it would be let go at the
 * end of its statement, and whoever took it would write believing nobody else could.
 */
final class LocksHeldInATransactionTest extends KernelTestCase
{
    /** @return iterable<string, array{string}> */
    public static function locks(): iterable
    {
        yield 'a row to be written' => ['SELECT id FROM company LIMIT 1 FOR UPDATE'];
        yield 'a row passed over when another holds it' => ['SELECT id FROM company LIMIT 1 FOR UPDATE SKIP LOCKED'];
        yield 'a row to be written, its key left alone' => ["SELECT id FROM company LIMIT 1\n FOR NO KEY  UPDATE"];
        yield 'one row of two joined' => ['SELECT c.id FROM company c LIMIT 1 FOR UPDATE OF c'];
        yield 'a row to be read' => ['SELECT id FROM company LIMIT 1 FOR SHARE'];
        yield 'a row to be named' => ['SELECT id FROM company LIMIT 1 for key share'];
        yield 'a name' => ['SELECT pg_advisory_xact_lock(1)'];
        yield 'a name, if nobody holds it' => ['SELECT pg_try_advisory_xact_lock_shared(1)'];
    }

    #[DataProvider('locks')]
    public function testOutsideATransactionItIsRefusedHoweverItIsSent(string $sql): void
    {
        $connection = self::connection();
        $ways = [
            static fn (): mixed => $connection->fetchOne($sql),
            static fn (): mixed => $connection->executeStatement($sql),
            // The same with a value bound, which goes another way to the server.
            static fn (): mixed => $connection->fetchOne("SELECT 1 WHERE 1 = ? AND EXISTS ($sql)", [1]),
        ];
        foreach ($ways as $way) {
            self::assertTrue(self::refused($way), $sql);
        }
    }

    #[DataProvider('locks')]
    public function testInsideOneItIsTaken(string $sql): void
    {
        $connection = self::connection();
        $connection->transactional(static function (Connection $connection) use ($sql): void {
            $connection->fetchOne($sql);
            // One transaction inside another ends without ending it.
            $connection->transactional(static fn (Connection $connection): mixed => $connection->fetchOne($sql));
            $connection->fetchOne($sql);
        });

        self::assertTrue(self::refused(static fn (): mixed => $connection->fetchOne($sql)), 'the transaction is over');
    }

    public function testARolledBackOneHoldsNothingMore(): void
    {
        $connection = self::connection();
        $connection->beginTransaction();
        $connection->fetchOne('SELECT pg_advisory_xact_lock(1)');
        $connection->rollBack();

        self::assertTrue(self::refused(static fn (): mixed => $connection->fetchOne('SELECT pg_advisory_xact_lock(1)')));
    }

    /** What a session holds until it lets go itself (a submission's claim) needs none, nor does a read. */
    public function testASessionsOwnLockAndAReadNeedNone(): void
    {
        $connection = self::connection();
        self::assertTrue($connection->fetchOne('SELECT pg_try_advisory_lock(1)'));
        self::assertTrue($connection->fetchOne('SELECT pg_advisory_unlock(1)'));
        self::assertSame('for the share', $connection->fetchOne("SELECT 'for the share'"));
    }

    /** @param \Closure(): mixed $way */
    private static function refused(\Closure $way): bool
    {
        try {
            $way();
        } catch (\LogicException $refused) {
            self::assertStringContainsString('inside the transaction that relies on it', $refused->getMessage());

            return true;
        }

        return false;
    }

    private static function connection(): Connection
    {
        self::bootKernel();

        return static::getContainer()->get(Connection::class);
    }
}
