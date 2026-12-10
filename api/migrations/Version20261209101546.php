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
 * A file sent to be imported, as a job the worker runs: the job, where it stands and what came of it, and beside it the
 * file's bytes until it ends. Two tables of their own, added: nothing existing changes.
 */
final class Version20261209101546 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'import_job and import_job_file: a file sent to be imported, run by the worker';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE import_job (id UUID NOT NULL, subject VARCHAR(32) NOT NULL, account_id UUID NOT NULL, options JSON NOT NULL, file_name VARCHAR(255) NOT NULL, content_hash VARCHAR(64) NOT NULL, step_up_proved BOOLEAN NOT NULL, status VARCHAR(20) NOT NULL, reason VARCHAR(64) DEFAULT NULL, report JSON DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, company_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_import_job_created ON import_job (created_at)');
        $this->addSql('CREATE INDEX IDX_6FB54078979B1AD6 ON import_job (company_id)');
        $this->addSql('ALTER TABLE import_job ADD CONSTRAINT FK_6FB54078979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE import_job_file (bytes BYTEA NOT NULL, job_id UUID NOT NULL, company_id UUID NOT NULL, PRIMARY KEY (job_id))');
        $this->addSql('CREATE INDEX IDX_A2FCFEAB979B1AD6 ON import_job_file (company_id)');
        $this->addSql('ALTER TABLE import_job_file ADD CONSTRAINT FK_A2FCFEAB979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE import_job_file ADD CONSTRAINT FK_A2FCFEABBE04EA9 FOREIGN KEY (job_id) REFERENCES import_job (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_job_file DROP CONSTRAINT FK_A2FCFEAB979B1AD6');
        $this->addSql('ALTER TABLE import_job_file DROP CONSTRAINT FK_A2FCFEABBE04EA9');
        $this->addSql('ALTER TABLE import_job DROP CONSTRAINT FK_6FB54078979B1AD6');
        $this->addSql('DROP TABLE import_job_file');
        $this->addSql('DROP TABLE import_job');
    }
}
