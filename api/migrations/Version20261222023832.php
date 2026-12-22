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
 * A price a cost moved away remembers whether a file could not reach it, so putting it back puts the mark back. A column
 * added; a price that followed before still carries the mark of the one it replaced, which goes with that one.
 */
final class Version20261222023832 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'product.price_followed_not_reached: whether the price a follow put aside was one a file could not reach.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD price_followed_not_reached BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('UPDATE product SET price_followed_not_reached = true, price_not_reached = false WHERE price_not_reached AND price_followed_from IS NOT NULL AND price_followed_from <> unit_price_net');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP price_followed_not_reached');
    }
}
