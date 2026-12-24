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
 * A wording copied where its text moved says whose copy it is, so the start that finds the row it came from gone, taken
 * back by the release before, takes the copy back too. The roles' names were copied by the migration that moved them.
 */
final class Version20261223220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'text_override.copied_from: the file whose wording a moved text\'s was copied from.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE text_override ADD copied_from VARCHAR(64) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE text_override copy SET copied_from = 'roles'
            FROM text_override source
            WHERE source.domain = 'roles'
              AND copy.domain = 'emails'
              AND copy.text_key = 'roles.' || source.text_key
              AND copy.value = source.value
              AND copy.updated_at = source.updated_at
              AND copy.language = source.language
              AND copy.company_id IS NOT DISTINCT FROM source.company_id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE text_override DROP copied_from');
    }
}
