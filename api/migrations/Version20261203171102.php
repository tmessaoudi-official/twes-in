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
 * A company paying the invoice stamp on its declaration says so on its invoices, with its authorization when it holds
 * one (docs/fiscal/TN.md § 4, CDET art. 127). Every company starts without, as nothing was asked before.
 */
final class Version20261203171102 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Whether a company pays the stamp on its declaration, and its authorization';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company ADD stamp_on_declaration BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE company ADD stamp_authorization VARCHAR(200) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP stamp_on_declaration');
        $this->addSql('ALTER TABLE company DROP stamp_authorization');
    }
}
