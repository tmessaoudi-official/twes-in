<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Every release so far was kept as the company's own clock read, in a column read as UTC: an hour late in Tunis. */
final class Version20261226114500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'stock_lot.released_at: the moment an expired lot was released, as every other moment is kept.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE stock_lot SET released_at = released_at AT TIME ZONE c.timezone AT TIME ZONE 'UTC'
              FROM company c WHERE c.id = stock_lot.company_id AND released_at IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE stock_lot SET released_at = released_at AT TIME ZONE 'UTC' AT TIME ZONE c.timezone
              FROM company c WHERE c.id = stock_lot.company_id AND released_at IS NOT NULL");
    }
}
