<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** An establishment no longer used is switched off: what named it keeps it, and nothing new may. */
final class Version20261226220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An establishment is switched off.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE establishment ADD is_active BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE establishment DROP is_active');
    }
}
