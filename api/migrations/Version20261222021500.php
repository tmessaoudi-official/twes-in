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
 * A support grant the installation ended keeps when its company was told, so each start tells it once at most. The
 * release before this one neither reads nor writes the column; what its rollback ended waits there as not yet told.
 */
final class Version20261222021500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'support_grant: when the end the installation gave it was told';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE support_grant ADD end_told_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE support_grant DROP end_told_at');
    }
}
