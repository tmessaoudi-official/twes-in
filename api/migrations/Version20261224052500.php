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
 * An import's undo names the movement it takes back, which it did not say: the reports count it off that movement's
 * column. An undo made before is given the opposite it was written as, the latest the same goods, place, lot and cost
 * came in by with a file before it and still standing then: taken one after the other, so two files of the same goods
 * undone in turn each have their own. A restore is given the one its undo names, whose source it keeps.
 */
final class Version20261224052500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'stock_movement.reverses_source_id: the imported movement an import\'s undo, or its restore, answers.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DO \$\$
            DECLARE u stock_movement;
            BEGIN
                FOR u IN SELECT * FROM stock_movement WHERE source_type = 'import_undo' AND reverses_source_id IS NULL ORDER BY at, id LOOP
                    UPDATE stock_movement SET reverses_source_id = (
                        SELECT i.id FROM stock_movement i
                         WHERE i.company_id = u.company_id AND i.product_id = u.product_id AND i.location_id = u.location_id AND i.import_run_id IS NOT NULL
                           AND i.lot_id IS NOT DISTINCT FROM u.lot_id AND i.unit_cost IS NOT DISTINCT FROM u.unit_cost AND i.quantity = -u.quantity AND i.at <= u.at
                           AND NOT EXISTS (
                               SELECT 1 FROM stock_movement before WHERE before.reverses_source_id = i.id AND before.source_type = 'import_undo'
                                  AND NOT EXISTS (SELECT 1 FROM stock_movement redo WHERE redo.source_type = 'import_redo' AND redo.source_id = before.source_id AND redo.at <= u.at))
                         ORDER BY i.at DESC, i.id DESC LIMIT 1)
                     WHERE id = u.id;
                END LOOP;
            END \$\$");
        $this->addSql("UPDATE stock_movement r SET reverses_source_id = u.reverses_source_id FROM stock_movement u
            WHERE r.source_type = 'import_redo' AND r.reverses_source_id IS NULL AND u.source_type = 'import_undo' AND u.source_id = r.source_id AND u.company_id = r.company_id");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE stock_movement SET reverses_source_id = NULL WHERE source_type IN ('import_undo', 'import_redo')");
    }
}
