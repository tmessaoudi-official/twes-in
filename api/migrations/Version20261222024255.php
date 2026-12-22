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
 * What stopped a schedule, kept beside its pause: the run that found its model could no longer be copied says why. One
 * already stopped, or paused by a person, says nothing, as before.
 */
final class Version20261222024255 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What stopped a recurring invoice or a recurring expense';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurring_invoice ADD stopped_by VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE recurring_expense ADD stopped_by VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurring_expense DROP stopped_by');
        $this->addSql('ALTER TABLE recurring_invoice DROP stopped_by');
    }
}
