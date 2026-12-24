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
 * A deletion asked for and a closing keep the moment their person was told they could take it back until: a change of the
 * platform's days moves neither. Those already waiting have none and read the platform's days, as they did.
 */
final class Version20261223173000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An account deletion and a company closing keep the moment promised to take them back.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD deletion_final_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE company ADD reopen_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP reopen_until');
        $this->addSql('ALTER TABLE "user" DROP deletion_final_at');
    }
}
