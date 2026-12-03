<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Audit\Infrastructure\Doctrine\OwnerJournalValues;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\StressDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * What app:audit:forget-values rewrites, for real, on a database this case makes for itself (`…_test<token>_journal`)
 * holding a journal table shaped as audit_log, dropped after: every key the journal no longer holds becomes "erased" at
 * any depth, read a few entries at a time, and nothing else of an entry changes, a word naming a field included.
 */
final class OwnerJournalValuesTest extends TestCase
{
    private string $database;
    private ?Connection $connection = null;

    protected function setUp(): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        $this->database = (StressDatabase::owner()['dbname'] ?? 'twes').'_test'.(\is_string($token) ? $token : '').'_journal';
        // Only ever a database of this case's own making: dropped again whatever happens.
        self::assertMatchesRegularExpression('/^twes_test\w*_journal$/', $this->database);
        $server = $this->server();
        $server->executeStatement('DROP DATABASE IF EXISTS '.$server->quoteSingleIdentifier($this->database).' WITH (FORCE)');
        $server->executeStatement('CREATE DATABASE '.$server->quoteSingleIdentifier($this->database));
        $server->close();
        $this->connection()->executeStatement('CREATE TABLE audit_log (id UUID NOT NULL, action VARCHAR(64) NOT NULL, changes JSONB NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->connection?->close();
        $server = $this->server();
        $server->executeStatement('DROP DATABASE IF EXISTS '.$server->quoteSingleIdentifier($this->database).' WITH (FORCE)');
        $server->close();
    }

    public function testEveryHeldValueBecomesErasedAndNothingElseChanges(): void
    {
        $entries = [
            '00000000-0000-7000-8000-000000000001' => ['auth.login_failed', '{"email": "ahmed@example.tn", "reason": "bad_password"}', '{"email": "erased", "reason": "bad_password"}'],
            '00000000-0000-7000-8000-000000000002' => ['customer.updated', '{"fields": ["email", "phone"]}', null],
            '00000000-0000-7000-8000-000000000003' => ['invoice.issued', '{"lines": [{"customer": "Ahmed", "quantity": 2.000}], "company": {"name": "Carthage Conseil"}}', '{"lines": [{"customer": "erased", "quantity": 2.000}], "company": "erased"}'],
            '00000000-0000-7000-8000-000000000004' => ['user.erased', '{"email": "erased"}', null],
            '00000000-0000-7000-8000-000000000005' => ['note.added', '{"note": "\"email\": written in a note"}', null],
            '00000000-0000-7000-8000-000000000006' => ['customer.updated', '{"phone": null}', null],
            '00000000-0000-7000-8000-000000000007' => ['payment.recorded', '{"iban": "TN5910006035183598478831", "amount": 12.500}', '{"iban": "erased", "amount": 12.500}'],
        ];
        $connection = $this->connection();
        foreach ($entries as $id => [$action, $changes]) {
            $connection->insert('audit_log', ['id' => $id, 'action' => $action, 'changes' => $changes]);
        }
        $before = $this->changes();
        // Two at a time, so the walk goes through every page of the journal.
        $journal = new OwnerJournalValues($connection, 2);

        self::assertSame(['entries' => 3, 'values' => 4], $journal->held());
        self::assertSame($before, $this->changes(), 'counting changes nothing');

        self::assertSame(['entries' => 3, 'values' => 4], $journal->forget());

        $expected = [];
        foreach ($entries as $id => [, $changes, $after]) {
            $expected[$id] = Rows::text($connection->fetchOne('SELECT ?::jsonb::text', [$after ?? $changes]));
        }
        self::assertSame($expected, $this->changes());
        self::assertSame(['entries' => 0, 'values' => 0], $journal->held(), 'run again, it finds nothing left');
    }

    /** @return array<string, string> */
    private function changes(): array
    {
        $changes = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT id, changes::text AS changes FROM audit_log ORDER BY id') as $row) {
            $changes[Rows::text($row['id'])] = Rows::text($row['changes']);
        }

        return $changes;
    }

    private function connection(): Connection
    {
        return $this->connection ??= DriverManager::getConnection(['dbname' => $this->database] + StressDatabase::owner());
    }

    private function server(): Connection
    {
        return DriverManager::getConnection(['dbname' => 'postgres'] + StressDatabase::owner());
    }
}
