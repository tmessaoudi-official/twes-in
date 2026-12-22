<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261222002631;
use Psr\Log\NullLogger;

/**
 * Covered time a late payment had carried to the hour of its confirmation is brought to the end of that day, in the
 * company's zone; time an operator typed was whole already and stays.
 */
final class CoveredDayMigrationTest extends ApiTestCase
{
    public function testTheLastDayPaidForIsCoveredToItsEnd(): void
    {
        $confirmed = $this->subscribed('Confirmée', '2027-01-01 10:00:00+01', '2027-01-01 10:00:00+01');
        $typed = $this->subscribed('Saisie', '2027-01-01 23:59:59+01', null);

        $this->migrate();

        self::assertSame(['2027-01-01 23:59:59', '2027-01-01 23:59:59'], $this->endOf($confirmed), 'and its owners are not told again of the same day');
        self::assertSame(['2027-01-01 23:59:59', null], $this->endOf($typed));
    }

    private function subscribed(string $name, string $paidUntil, ?string $toldFor): string
    {
        $id = $this->createCompany($name)->getId()->toRfc4122();
        $this->em()->getConnection()->insert('subscription', [
            'id' => $id, 'company_id' => $id, 'period_count' => 1, 'period_unit' => 'month', 'paid_until' => $paidUntil,
            'lapse_told_for' => $toldFor, 'created_at' => '2026-12-01 10:00:00+01', 'updated_at' => '2026-12-01 10:00:00+01',
        ]);

        return $id;
    }

    /** @return list<mixed> the end of the time paid for and the one its owners were told, as Tunis reads them */
    private function endOf(string $companyId): array
    {
        $row = $this->em()->getConnection()->fetchNumeric("SELECT to_char(paid_until AT TIME ZONE 'Africa/Tunis', 'YYYY-MM-DD HH24:MI:SS'), to_char(lapse_told_for AT TIME ZONE 'Africa/Tunis', 'YYYY-MM-DD HH24:MI:SS') FROM subscription WHERE company_id = ?", [$companyId]);
        self::assertIsArray($row);

        return $row;
    }

    private function migrate(): void
    {
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261222002631.php';
        $connection = $this->em()->getConnection();
        $migration = new Version20261222002631($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            self::assertSame([], $query->getParameters());
            $connection->executeStatement($query->getStatement());
        }
    }
}
