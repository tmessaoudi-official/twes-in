<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A subscription carried forward by a late payment ended at the hour its operator confirmed it, on a day said to be paid
 * for: such an end is brought to the last second of its day in the company's zone, as terms typed by an operator are. The
 * end its owners were told is near follows it, so nobody is told the same day twice. The release before this one reads the
 * column as it did.
 */
final class Version20261222002631 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'subscription: the last day paid for is covered to its end';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            WITH whole AS (
                SELECT s.id, s.paid_until AS was,
                    (date_trunc('day', s.paid_until AT TIME ZONE c.timezone) + INTERVAL '1 day' - INTERVAL '1 second') AT TIME ZONE c.timezone AS becomes
                FROM subscription s
                JOIN company c ON c.id = s.company_id
                WHERE s.paid_until IS NOT NULL
            )
            UPDATE subscription s SET
                paid_until = whole.becomes,
                lapse_told_for = CASE WHEN s.lapse_told_for = whole.was THEN whole.becomes ELSE s.lapse_told_for END
            FROM whole
            WHERE whole.id = s.id AND whole.becomes <> whole.was
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The hours a payment was confirmed at were never meant to end anything, and nothing kept them.
    }
}
