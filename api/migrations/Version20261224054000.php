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
 * A quote keeps every invoice it was given, not the last alone: one it was added to does not name it back. The journal
 * names those a quote invoiced again had before; the last is still the one the quote names.
 */
final class Version20261224054000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'quote.earlier_invoice_ids: the invoices a quote was given before the one it names.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote ADD earlier_invoice_ids JSONB DEFAULT \'[]\' NOT NULL');
        $this->addSql("UPDATE quote SET earlier_invoice_ids = told.ids FROM (
                SELECT q.id, jsonb_agg(i.id::text ORDER BY a.at, a.id) AS ids
                  FROM audit_log a
                  JOIN quote q ON q.id = a.entity_id AND q.company_id = a.company_id
                  JOIN invoice i ON i.id::text = a.changes->>'invoiceId' AND i.company_id = q.company_id
                 WHERE a.entity_type = 'quote' AND a.action = 'quote.invoiced' AND i.id IS DISTINCT FROM q.invoice_id
                 GROUP BY q.id
            ) told WHERE told.id = quote.id");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote DROP earlier_invoice_ids');
    }
}
