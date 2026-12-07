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
 * Each document issued, validated or sent keeps the logo it printed that day, by a key to the stored file, so the file
 * stays while a document names it and a reprint in the look it was issued in shows that logo. An issued invoice writes
 * it with the rest when it is issued, and the fiscal guard refuses it afterwards as any column it does not free. The
 * release before this one writes none: its documents read the company's logo as it is now, as they did.
 */
final class Version20261207024336 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The logo each issued, validated or sent document printed, kept by its stored file.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice ADD logo_file_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_invoice_logo_file ON invoice (logo_file_id)');
        $this->addSql('ALTER TABLE invoice ADD CONSTRAINT fk_invoice_logo_file FOREIGN KEY (logo_file_id) REFERENCES file (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE delivery_note ADD logo_file_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_delivery_note_logo_file ON delivery_note (logo_file_id)');
        $this->addSql('ALTER TABLE delivery_note ADD CONSTRAINT fk_delivery_note_logo_file FOREIGN KEY (logo_file_id) REFERENCES file (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE quote ADD logo_file_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_quote_logo_file ON quote (logo_file_id)');
        $this->addSql('ALTER TABLE quote ADD CONSTRAINT fk_quote_logo_file FOREIGN KEY (logo_file_id) REFERENCES file (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE purchase_order ADD logo_file_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_purchase_order_logo_file ON purchase_order (logo_file_id)');
        $this->addSql('ALTER TABLE purchase_order ADD CONSTRAINT fk_purchase_order_logo_file FOREIGN KEY (logo_file_id) REFERENCES file (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP logo_file_id');
        $this->addSql('ALTER TABLE delivery_note DROP logo_file_id');
        $this->addSql('ALTER TABLE quote DROP logo_file_id');
        $this->addSql('ALTER TABLE purchase_order DROP logo_file_id');
    }
}
