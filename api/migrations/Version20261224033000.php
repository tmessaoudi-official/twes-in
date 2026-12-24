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
 * A merge of products left the product kept with two main places in one establishment, and deleting a place left the
 * next one no main place: the places are numbered from 0 again, in the order they are listed. The release before reads
 * the same numbers.
 */
final class Version20261224033000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'product_home_location: one main place per product and establishment, the first in order.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE product_home_location h SET position = o.rank
              FROM (SELECT id, row_number() OVER (PARTITION BY product_id, establishment_id ORDER BY position, created_at, id) - 1 AS rank FROM product_home_location) o
             WHERE o.id = h.id AND h.position <> o.rank
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The ranks before told no order a person chose.
    }
}
