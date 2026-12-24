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
 * A file or a photo taken off a record keeps the moment it can be put back from the bin until, as a deleted record does.
 * Those taken off already have none and read the company's window, as they did.
 */
final class Version20261223180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A file taken off a record keeps until when the bin offers it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attachment ADD undoable_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE product_photo ADD undoable_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_photo DROP undoable_until');
        $this->addSql('ALTER TABLE attachment DROP undoable_until');
    }
}
