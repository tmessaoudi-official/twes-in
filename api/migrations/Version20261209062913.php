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
 * « Annuler ce mouvement »: a counter-movement names the movement it takes back, and a movement is taken back once at
 * most, which the partial unique index holds against two people pressing at the same moment. A column added, nullable,
 * so the release before reads and writes the table as it did.
 */
final class Version20261209062913 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A stock movement may name the movement it takes back, once at most.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement ADD reverses_movement_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stock_movement ADD CONSTRAINT FK_BB1BC1B558D1E167 FOREIGN KEY (reverses_movement_id) REFERENCES stock_movement (id) NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_movement_reverses_movement ON stock_movement (reverses_movement_id) WHERE (reverses_movement_id IS NOT NULL)'); // contract: on the column added above alone, which the release before never writes: its rows stay null, outside the index
        $this->addSql('CREATE INDEX IDX_BB1BC1B558D1E167 ON stock_movement (reverses_movement_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement DROP CONSTRAINT FK_BB1BC1B558D1E167');
        $this->addSql('DROP INDEX uniq_stock_movement_reverses_movement');
        $this->addSql('DROP INDEX IDX_BB1BC1B558D1E167');
        $this->addSql('ALTER TABLE stock_movement DROP reverses_movement_id');
    }
}
