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
 * A confirmed payment keeps how many billing periods the operator took it for, which nothing else said afterwards. The
 * payments confirmed before keep none: the periods named then were never written. The release before this one does not
 * read the column, and a payment it confirms keeps none either.
 */
final class Version20261222003005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'payment_declaration: the billing periods a confirmation covered';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_declaration ADD periods_covered SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_declaration DROP periods_covered');
    }
}
