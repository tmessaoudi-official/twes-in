<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A draft given up before this keeps none: what the company chose, and what else was credited, that day is not known. */
final class Version20261224061500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'invoice.given_up_figures: what a draft invoice or credit note came to when it was cancelled.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice ADD given_up_figures JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP given_up_figures');
    }
}
