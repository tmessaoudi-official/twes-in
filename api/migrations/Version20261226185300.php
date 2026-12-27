<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226185300 extends AbstractMigration
{
    private const array INDEXES = [
        'idx_invoice_company_issued' => 'invoice (company_id, issue_date)',
        'idx_invoice_company_status' => 'invoice (company_id, status, document_type, customer_id, id)',
        'idx_payment_company_date' => 'payment (company_id, payment_date)',
        'idx_quote_company_created' => 'quote (company_id, created_at, id)',
        'idx_quote_company_status' => 'quote (company_id, status, customer_id, id)',
        'idx_delivery_note_company_created' => 'delivery_note (company_id, created_at, id)',
        'idx_delivery_note_company_status' => 'delivery_note (company_id, status, customer_id, id)',
        'idx_purchase_order_company_created' => 'purchase_order (company_id, created_at, id)',
        'idx_purchase_order_company_status' => 'purchase_order (company_id, status, id)',
    ];

    public function getDescription(): string
    {
        return 'Indexes for the home page and the document lists of a company with a hundred thousand documents.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $name => $columns) {
            $this->addSql("CREATE INDEX $name ON $columns");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $this->addSql("DROP INDEX $name");
        }
    }
}
