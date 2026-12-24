<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/health/deep: what the monitor reads every minute (docs/START.md § 15). Only the bearer of the instance's
 * monitor token gets an answer; to anyone else, and on a machine with no token, it does not exist.
 */
final class DeepHealthTest extends WebTestCase
{
    private const string TOKEN = 'monitor-token-for-the-test-0123456789';

    protected function tearDown(): void
    {
        foreach (['MONITOR_TOKEN', 'BACKUP_EXPECTED'] as $name) {
            $_SERVER[$name] = $_ENV[$name] = '';
        }
        parent::tearDown();
    }

    public function testWithoutATokenConfiguredItDoesNotExist(): void
    {
        $client = self::client(token: '');
        $client->request('GET', '/api/health/deep', server: ['HTTP_AUTHORIZATION' => 'Bearer ']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testAWrongOrMissingBearerFindsNothing(): void
    {
        $client = self::client();
        $client->request('GET', '/api/health/deep');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/api/health/deep', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN.'x']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheMonitorReadsAHealthyServer(): void
    {
        $client = self::client();
        $body = self::read($client);

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $body['status']);
        self::assertSame([], $body['failing']);
        self::assertSame(0, $body['readings']['failedMessages']);
        self::assertNull($body['readings']['oldestWaitingSeconds']);
        self::assertIsFloat($body['readings']['diskFree']);
        self::assertSame('not expected', $body['readings']['archiving']);
    }

    /** A start step that failed (infra/api/docker-entrypoint.sh keeps it as <step>.failed) is named until a start runs it. */
    public function testAStartStepThatFailedIsReported(): void
    {
        $client = self::client();
        $directory = self::getContainer()->getParameter('app.health.start_steps_directory');
        $mark = $directory.'/app:invoices:seal-chain.failed';
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($mark, "the chain broke\n");
        try {
            $body = self::read($client);
        } finally {
            unlink($mark);
        }

        self::assertResponseIsSuccessful();
        self::assertSame('warning', $body['status'], 'the api answers and the release stays; who watches it is told which step');
        self::assertSame(['startSteps'], $body['failing']);
        self::assertSame(['app:invoices:seal-chain'], $body['readings']['failedStartSteps']);
    }

    public function testAMessageThatFailedForGoodIsReported(): void
    {
        $client = self::client();
        self::queue($client, 'failed', '-1 hour');

        $body = self::read($client);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['failedMessages'], $body['failing']);
        self::assertSame(1, $body['readings']['failedMessages']);
    }

    public function testAMessageNobodyPicksUpIsReported(): void
    {
        $client = self::client();
        self::queue($client, 'async', '-11 minutes');
        // A retry scheduled for later is not waiting yet.
        self::queue($client, 'async', '+30 minutes');

        $body = self::read($client);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['oldestWaiting'], $body['failing']);
        self::assertGreaterThanOrEqual(660, $body['readings']['oldestWaitingSeconds']);
        self::assertLessThan(1800, $body['readings']['oldestWaitingSeconds']);
    }

    public function testARetryScheduledForLaterIsNotWaiting(): void
    {
        $client = self::client();
        self::queue($client, 'async', '+30 minutes');

        $body = self::read($client);

        self::assertResponseIsSuccessful();
        self::assertNull($body['readings']['oldestWaitingSeconds']);
    }

    public function testAMessageBeingHandledIsNotWaiting(): void
    {
        $client = self::client();
        self::queue($client, 'async', '-11 minutes', delivered: true);

        self::read($client);

        self::assertResponseIsSuccessful();
    }

    /**
     * An import or a demo's build runs for minutes, one at a time: a message behind one its consumer still holds, which
     * it says every thirty seconds, waits its turn. One nobody holds, or held by a consumer that went silent, waits.
     */
    #[TestWith(['imports', '-20 seconds', '-20 minutes', false])]
    #[TestWith(['demo', '-20 seconds', '-20 minutes', false])]
    #[TestWith(['imports', '-3 minutes', '-20 minutes', true], 'its consumer silent')]
    #[TestWith(['imports', null, '-20 minutes', true], 'no consumer holding any')]
    #[TestWith(['imports', '-20 seconds', '-3 hours', true], 'behind one that never ends')]
    #[TestWith(['async', '-20 seconds', '-20 minutes', true], 'a mail, which never waits behind long work')]
    public function testAJobWaitingItsTurnBehindALongOneIsNotReported(string $queue, ?string $heldAt, string $waitingSince, bool $reported): void
    {
        $client = self::client();
        if (null !== $heldAt) {
            self::queue($client, $queue, '-30 minutes', heldAt: $heldAt);
        }
        // Held on another queue, which says nothing of this one.
        self::queue($client, 'events', '-30 minutes', heldAt: '-20 seconds');
        self::queue($client, $queue, $waitingSince);

        $body = self::read($client);

        self::assertSame($reported ? ['oldestWaiting'] : [], $body['failing']);
        self::assertSame($reported, null !== $body['readings']['oldestWaitingSeconds']);
    }

    /**
     * A job's whole work is one transaction, and what its consumer says while it runs is part of it: from another session
     * the message reads as last said before the work began, however long ago, and is held all the same. One whose
     * consumer is gone holds nothing: its transaction went with it.
     */
    #[TestWith([true])]
    #[TestWith([false], 'its consumer gone')]
    public function testAJobHeldInsideItsOwnLongTransactionIsStillHeld(bool $alive): void
    {
        $client = self::client();
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $params = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url);
        $params['dbname'] = $connection->getDatabase() ?? self::fail('The test connection names no database.');
        $consumer = DriverManager::getConnection($params);
        $held = $consumer->fetchOne(<<<'SQL'
            INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at)
            -- test-clock: committed by a session of its own, on the clock the deep health reads
            SELECT '{}', '[]', 'imports', at, at, at FROM (SELECT now() AT TIME ZONE 'UTC' - interval '10 minutes' AS at) placed RETURNING id
            SQL);
        self::assertIsInt($held);
        // Taken back before the message goes: the row read is locked until the reading's own transaction ends, here the test's.
        $connection->beginTransaction();
        try {
            if ($alive) {
                $consumer->beginTransaction();
                // test-clock: as Messenger's keepalive writes it, with the wall clock
                $consumer->executeStatement("UPDATE messenger_messages SET delivered_at = now() AT TIME ZONE 'UTC' WHERE id = ?", [$held]);
            }
            self::queue($client, 'imports', '-20 minutes');

            $body = self::read($client);
        } finally {
            $connection->rollBack();
            if ($consumer->isTransactionActive()) {
                $consumer->rollBack();
            }
            $consumer->executeStatement('DELETE FROM messenger_messages WHERE id = ?', [$held]);
            $consumer->close();
        }

        self::assertSame($alive ? [] : ['oldestWaiting'], $body['failing']);
    }

    /** The test database archives nothing, as a machine whose backup layer is missing or broken would. */
    public function testWhereBackupsRunArchivingMustWork(): void
    {
        $client = self::client(backups: true);
        $body = self::read($client);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['archiving'], $body['failing']);
        self::assertSame('off', $body['readings']['archiving']);
    }

    public function testNoSessionIsOpened(): void
    {
        $client = self::client();
        self::read($client);

        self::assertResponseHeaderSame('cache-control', 'no-cache, private');
        self::assertNull($client->getResponse()->headers->getCookies()[0] ?? null);
    }

    private static function client(string $token = self::TOKEN, bool $backups = false): KernelBrowser
    {
        $_SERVER['MONITOR_TOKEN'] = $_ENV['MONITOR_TOKEN'] = $token;
        $_SERVER['BACKUP_EXPECTED'] = $_ENV['BACKUP_EXPECTED'] = $backups ? '1' : '0';

        return static::createClient();
    }

    /** @return array{status: string, failing: list<string>, readings: array<string, mixed>} */
    private static function read(KernelBrowser $client): array
    {
        $client->request('GET', '/api/health/deep', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN]);
        /** @var array{status: string, failing: list<string>, readings: array<string, mixed>} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body;
    }

    private static function queue(KernelBrowser $client, string $queue, string $availableIn, bool $delivered = false, ?string $heldAt = null): void
    {
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        // Placed on the database's clock, which the reading measures with: inside the test's transaction that clock
        // stands at the transaction's start, before this line runs, so a time taken from PHP's clock reads younger.
        // Cut to the second, as Messenger writes it: the column keeps whole seconds and would round half of them up.
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at)
                SELECT '{}', '[]', :queue, at, at, CASE WHEN :delivered THEN at ELSE clock + CAST(:heldAt AS interval) END
                -- test-clock: the deep health reads a queue's age on the database's clock, so the message is placed on it
                FROM (SELECT date_trunc('second', now() AT TIME ZONE 'UTC') AS clock) read, LATERAL (SELECT clock + CAST(:availableIn AS interval) AS at) placed
                SQL,
            ['queue' => $queue, 'availableIn' => $availableIn, 'delivered' => $delivered, 'heldAt' => $heldAt],
            ['delivered' => ParameterType::BOOLEAN],
        );
    }
}
