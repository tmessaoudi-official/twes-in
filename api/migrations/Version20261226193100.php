<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226193100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The open invoices counted from their index alone, and those not chained yet read in their order of issue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_invoice_open_due');
        $this->addSql("CREATE INDEX idx_invoice_open_due ON invoice (company_id, due_date, customer_id, amount_due, id) WHERE document_type = 'invoice' AND status IN ('issued', 'partially_paid')");
        $this->addSql('DROP INDEX idx_invoice_unsealed');
        $this->addSql('CREATE INDEX idx_invoice_unsealed ON invoice (company_id, establishment_id, document_type, issue_date) WHERE ((chain_hash IS NULL) AND (number IS NOT NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_invoice_unsealed');
        $this->addSql('CREATE INDEX idx_invoice_unsealed ON invoice (company_id, establishment_id, document_type) WHERE ((chain_hash IS NULL) AND (number IS NOT NULL))');
        $this->addSql('DROP INDEX idx_invoice_open_due');
        $this->addSql("CREATE INDEX idx_invoice_open_due ON invoice (company_id, due_date, customer_id, amount_due) WHERE document_type = 'invoice' AND status IN ('issued', 'partially_paid')");
    }
}
