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
 * An invoice, a quote and a delivery note keep whether their prices were typed net of tax or tax included. Every one
 * made so far was typed net, the only way there was.
 */
final class Version20261226234000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invoices, quotes and delivery notes keep the basis their prices were typed on.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE invoice ADD tax_basis VARCHAR(16) DEFAULT 'exclusive' NOT NULL");
        $this->addSql("ALTER TABLE quote ADD tax_basis VARCHAR(16) DEFAULT 'exclusive' NOT NULL");
        $this->addSql("ALTER TABLE delivery_note ADD tax_basis VARCHAR(16) DEFAULT 'exclusive' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP tax_basis');
        $this->addSql('ALTER TABLE quote DROP tax_basis');
        $this->addSql('ALTER TABLE delivery_note DROP tax_basis');
    }
}
