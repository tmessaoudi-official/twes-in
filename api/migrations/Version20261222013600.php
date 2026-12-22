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
 * The invitation read the roles' names from a text file of its own, which named three roles of five; every mail reads
 * them from the mails' texts now. What a company or the installation had written over one of the three follows it there,
 * but where it has already worded that name among the mails: the wording in force there stays.
 */
final class Version20261222013600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'text_override: a role\'s name worded for the invitation follows it among the mails\' texts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE text_override
            SET domain = 'emails', text_key = 'roles.' || text_key, version = version + 1
            WHERE domain = 'roles'
              AND NOT EXISTS (
                  SELECT 1 FROM text_override kept
                  WHERE kept.domain = 'emails'
                    AND kept.text_key = 'roles.' || text_override.text_key
                    AND kept.language = text_override.language
                    AND kept.company_id IS NOT DISTINCT FROM text_override.company_id
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE text_override
            SET domain = 'roles', text_key = substr(text_key, length('roles.') + 1), version = version + 1
            WHERE domain = 'emails'
              AND text_key IN ('roles.owner', 'roles.admin', 'roles.member')
              AND NOT EXISTS (
                  SELECT 1 FROM text_override kept
                  WHERE kept.domain = 'roles'
                    AND 'roles.' || kept.text_key = text_override.text_key
                    AND kept.language = text_override.language
                    AND kept.company_id IS NOT DISTINCT FROM text_override.company_id
              )
            SQL);
    }
}
