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
 * A credit note's goods may come back in several times, as each sale it corrects is moved: its returns of a product at
 * one place and lot are numbered, and the source key takes the number, so each is still written once. The release before
 * this one never writes the column, so its rows are all part 0 and meet the key they met.
 */
final class Version20261221232127 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A document\'s stock movements of one product, place and lot are numbered.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement ADD source_part SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('DROP INDEX uniq_stock_movement_source');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_movement_source ON stock_movement (source_type, source_id, product_id, location_id, kind, lot_id, source_part) NULLS NOT DISTINCT WHERE (source_id IS NOT NULL)'); // contract: the key it replaces with one more column, which refuses nothing that one took
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_stock_movement_source');
        $this->addSql('CREATE UNIQUE INDEX uniq_stock_movement_source ON stock_movement (source_type, source_id, product_id, location_id, kind, lot_id) NULLS NOT DISTINCT WHERE (source_id IS NOT NULL)');
        $this->addSql('ALTER TABLE stock_movement DROP source_part');
    }
}
