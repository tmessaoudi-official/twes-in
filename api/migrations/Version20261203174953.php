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
 * An invoice keeps the purchase attestation its customer's regime asks for (in Tunisia, a sale in VAT suspension:
 * docs/fiscal/TN.md, Code de la TVA art. 11-I and 18-II): its number and its day. Every existing invoice has none.
 */
final class Version20261203174953 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The purchase attestation an invoice keeps: its number and its day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice ADD purchase_attestation_number VARCHAR(60) DEFAULT NULL');
        $this->addSql('ALTER TABLE invoice ADD purchase_attestation_date DATE DEFAULT NULL');
        // An attestation is its number and its day together, or none.
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT chk_invoice_purchase_attestation_whole CHECK ((purchase_attestation_number IS NULL) = (purchase_attestation_date IS NULL))'); // contract: names only the two columns added above, which the release before never writes, so both stay null and the rule holds for every row it writes
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP CONSTRAINT chk_invoice_purchase_attestation_whole');
        $this->addSql('ALTER TABLE invoice DROP purchase_attestation_number');
        $this->addSql('ALTER TABLE invoice DROP purchase_attestation_date');
    }
}
