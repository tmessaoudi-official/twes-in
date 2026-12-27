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
 * An establishment is deleted while nothing names it, which takes the settings' own « remove » permission, granted to
 * each role a company made for itself that already changed them, so it may do to an establishment what it does to the
 * rest. The built-in roles are the seed's to define. `jsonb_exists` rather than the `?` operator, which DBAL would read
 * as a parameter.
 *
 * Nothing records which roles held the permission before, so going down leaves the permissions as they are.
 */
final class Version20261226220100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The company settings have their own remove permission.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE role SET permissions = permissions || '["company.remove"]'::jsonb
            WHERE company_id IS NOT NULL
              AND jsonb_exists(permissions, 'company.settings')
              AND NOT jsonb_exists(permissions, 'company.remove')
            SQL);
    }

    public function down(Schema $schema): void
    {
    }
}
