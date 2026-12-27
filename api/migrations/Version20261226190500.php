<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A payment its company declared may be withdrawn while it waits; the one that follows takes its hold up. */
final class Version20261226190500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A declared payment may be withdrawn, and the next one takes its hold up.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_declaration ADD hold_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_declaration DROP CONSTRAINT chk_payment_declaration_status');
        $this->addSql("ALTER TABLE payment_declaration ADD CONSTRAINT chk_payment_declaration_status CHECK (status IN ('declared', 'confirmed', 'rejected', 'withdrawn') AND ((status = 'declared') = (decided_at IS NULL)))"); // contract: the check it replaces, one more status let in
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_declaration DROP CONSTRAINT chk_payment_declaration_status');
        $this->addSql("ALTER TABLE payment_declaration ADD CONSTRAINT chk_payment_declaration_status CHECK (status IN ('declared', 'confirmed', 'rejected') AND ((status = 'declared') = (decided_at IS NULL)))");
        $this->addSql('ALTER TABLE payment_declaration DROP hold_since');
    }
}
