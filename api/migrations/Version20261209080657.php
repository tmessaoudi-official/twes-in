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
 * What an import changed, for its undo: each record a file found again and changed, with each cell before and after, so
 * « Annuler cet import » writes the cells back. A table of its own, added: nothing existing changes.
 */
final class Version20261209080657 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'import_run_change: the records an import changed, each cell before and after';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE import_run_change (id UUID NOT NULL, table_name VARCHAR(63) NOT NULL, record_id UUID NOT NULL, identity JSON NOT NULL, changes JSON NOT NULL, company_id UUID NOT NULL, run_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_import_run_change_run ON import_run_change (run_id)');
        $this->addSql('CREATE INDEX IDX_88E1F10E979B1AD6 ON import_run_change (company_id)');
        $this->addSql('ALTER TABLE import_run_change ADD CONSTRAINT FK_88E1F10E979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE import_run_change ADD CONSTRAINT FK_88E1F10E84E3FEC4 FOREIGN KEY (run_id) REFERENCES import_run (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_run_change DROP CONSTRAINT FK_88E1F10E979B1AD6');
        $this->addSql('ALTER TABLE import_run_change DROP CONSTRAINT FK_88E1F10E84E3FEC4');
        $this->addSql('DROP TABLE import_run_change');
    }
}
