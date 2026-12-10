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
 * An import's undo and the restore of what it took become jobs of the worker beside the file sent: a job says which it
 * is and what it is for (the import taken back, the delete put back), carries no file then, and keeps what its work said
 * beyond its subject for the screen to say. Columns added; the two a file fills are left empty for the others; every job
 * written before is a file's.
 */
final class Version20261209125347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'import_job: kind, target_id and effects, for an import undone and an undo put back on the worker';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE import_job ADD kind VARCHAR(16) DEFAULT 'run' NOT NULL");
        $this->addSql('ALTER TABLE import_job ADD target_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE import_job ADD effects JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE import_job ALTER file_name DROP NOT NULL');
        $this->addSql('ALTER TABLE import_job ALTER content_hash DROP NOT NULL');
        $this->addSql('CREATE INDEX idx_import_job_target ON import_job (target_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_import_job_target');
        $this->addSql("DELETE FROM import_job WHERE kind <> 'run'");
        $this->addSql('ALTER TABLE import_job ALTER content_hash SET NOT NULL');
        $this->addSql('ALTER TABLE import_job ALTER file_name SET NOT NULL');
        $this->addSql('ALTER TABLE import_job DROP effects');
        $this->addSql('ALTER TABLE import_job DROP target_id');
        $this->addSql('ALTER TABLE import_job DROP kind');
    }
}
