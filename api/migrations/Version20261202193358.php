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
 * An invoice, a quote and a delivery note keep where their VAT was rounded, once per rate or line by line, when they are
 * issued, sent or validated, so a company changing the setting moves only what it drafts afterwards. A document made
 * before holds none and reads as once per rate, the only point there was.
 */
final class Version20261202193358 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invoices, quotes and delivery notes keep the VAT rounding point they were made under.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice ADD vat_rounding_point VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE quote ADD vat_rounding_point VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE delivery_note ADD vat_rounding_point VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP vat_rounding_point');
        $this->addSql('ALTER TABLE quote DROP vat_rounding_point');
        $this->addSql('ALTER TABLE delivery_note DROP vat_rounding_point');
    }
}
