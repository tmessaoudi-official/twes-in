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
 * A legal page's version keeps the shipped draft it was written beside, so a release whose draft of that page changed
 * tells the operator rather than writing over what they published. The versions before it keep none: the application
 * reads the draft an earlier seeded version was.
 */
final class Version20261207010756 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A legal text version keeps the hash of the shipped draft it was written beside';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE legal_text ADD draft_hash VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE legal_text DROP draft_hash');
    }
}
