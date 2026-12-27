<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A receipt of a purchase order recorded by mistake is cancelled: it stays, saying when and by whose account. */
final class Version20261226193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A receipt recorded by mistake says when it was cancelled, and by whom.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE goods_receipt ADD cancelled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE goods_receipt ADD cancelled_by UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE goods_receipt DROP cancelled_by');
        $this->addSql('ALTER TABLE goods_receipt DROP cancelled_at');
    }
}
