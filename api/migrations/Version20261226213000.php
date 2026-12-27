<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The changes of sign-in address waiting for their code.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE email_change (id UUID NOT NULL, user_id UUID NOT NULL, new_email VARCHAR(254) NOT NULL, code_hash VARCHAR(255) DEFAULT NULL, wrong_codes INT DEFAULT 0 NOT NULL, security_stamp VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_email_change_user ON email_change (user_id)');
        $this->addSql('ALTER TABLE email_change ADD CONSTRAINT FK_EMAIL_CHANGE_USER FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE email_change');
    }
}
