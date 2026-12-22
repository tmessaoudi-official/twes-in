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
 * A row a merge moves whole is remembered as it was moved, so the undo tells a value changed on the record kept since
 * from the one the merge brought. A column added; empty for a merge made before, whose undo moves the row as it now is.
 */
final class Version20261222000059 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'record_merge_move.snapshot: the row as the merge moved it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE record_merge_move ADD snapshot JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE record_merge_move DROP snapshot');
    }
}
