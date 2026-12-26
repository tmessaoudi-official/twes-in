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
 * Of the movements written before it, only an import's undo needs its unit, being the only one put back later: the
 * product it names could not change unit until now, so it is the product's.
 */
final class Version20261226143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'stock_movement.unit_id: the unit a quantity was counted in as it moved.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement ADD unit_id UUID DEFAULT NULL');
        $this->addSql("UPDATE stock_movement m SET unit_id = p.unit_id FROM product p WHERE p.id = m.product_id AND m.source_type = 'import_undo'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stock_movement DROP unit_id');
    }
}
