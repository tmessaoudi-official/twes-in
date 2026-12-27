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
 * A receipt's cost put right keeps the cost it replaced and who had typed it, and a cost entered afterwards who entered
 * it. For a cost entered late already, that is known only where goods had gone since: who recorded the share booked then.
 */
final class Version20261226230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A stock movement says who typed its cost, and a correction the cost it replaced.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement ADD cost_typed_by UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stock_movement ADD cost_replaced NUMERIC(15, 4) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE stock_movement receipt SET cost_typed_by = booked.recorded_by
            FROM stock_movement booked
            WHERE receipt.source_type = 'receipt' AND booked.source_type = 'cost_correction'
              AND booked.source_id = receipt.id AND booked.company_id = receipt.company_id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement DROP cost_typed_by');
        $this->addSql('ALTER TABLE stock_movement DROP cost_replaced');
    }
}
