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
 * A product keeps, beside the price a follow put aside, the cost that price was set against, so a company that asks it
 * reopens the review when that price is put back.
 */
final class Version20261202184444 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A product keeps the cost of the price a follow put aside, to reopen its review.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD price_followed_cost NUMERIC(14, 4) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP price_followed_cost');
    }
}
