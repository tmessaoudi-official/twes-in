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
 * The delivery notes an invoice credited whole left invoiced read as before it, so what did not come back into stock can
 * be invoiced again: what their next credit note does for them, for those credited before it did. A returned line naming
 * no line of its invoice cannot be counted here, so the notes of such an invoice stay as they are.
 */
final class Version20261223001500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The delivery notes of an invoice credited whole are left to invoice again.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            WITH credited AS (
                SELECT i.id
                  FROM invoice i
                  JOIN invoice c ON c.corrects_invoice_id = i.id AND c.status NOT IN ('draft', 'cancelled')
                 WHERE i.document_type = 'invoice'
                 GROUP BY i.id, i.total_net
                HAVING abs(sum(c.total_net)) >= i.total_net
                   AND NOT EXISTS (
                           SELECT 1 FROM invoice_line d
                            WHERE d.invoice_id = i.id AND d.deducts_invoice_id IS NOT NULL
                              AND NOT EXISTS (
                                      SELECT 1 FROM invoice_line g JOIN invoice cg ON cg.id = g.invoice_id
                                       WHERE cg.corrects_invoice_id = i.id AND cg.status NOT IN ('draft', 'cancelled') AND g.deducts_invoice_id = d.deducts_invoice_id))
                   AND NOT EXISTS (
                           SELECT 1 FROM invoice_line r JOIN invoice cr ON cr.id = r.invoice_id
                            WHERE cr.corrects_invoice_id = i.id AND cr.status NOT IN ('draft', 'cancelled') AND r.returned AND r.credited_line_id IS NULL)
            ), taken AS (
                SELECT l.source_delivery_note_line_id AS line,
                       CASE WHEN w.id IS NULL THEN l.quantity ELSE COALESCE((
                           SELECT sum(r.quantity) FROM invoice_line r JOIN invoice cr ON cr.id = r.invoice_id
                            WHERE r.credited_line_id = l.id AND r.returned AND cr.status NOT IN ('draft', 'cancelled')), 0) END AS quantity,
                       w.id IS NOT NULL AS given_back
                  FROM invoice_line l
                  JOIN invoice i ON i.id = l.invoice_id AND i.document_type = 'invoice' AND i.status NOT IN ('draft', 'cancelled')
                  LEFT JOIN credited w ON w.id = i.id
                 WHERE l.source_delivery_note_line_id IS NOT NULL
            )
            UPDATE delivery_note n
               SET status = CASE WHEN n.delivered THEN 'delivered' ELSE 'validated' END, invoiced_by_invoice_id = NULL
             WHERE n.status = 'invoiced'
               AND EXISTS (
                       SELECT 1 FROM delivery_note_line dl JOIN taken t ON t.line = dl.id
                        WHERE dl.delivery_note_id = n.id
                        GROUP BY dl.id, dl.quantity
                       HAVING dl.quantity > sum(t.quantity) AND bool_or(t.given_back))
            SQL);
    }

    public function down(Schema $schema): void
    {
        // What the notes read before is not kept: the release before reads them as any other note left to invoice.
    }
}
