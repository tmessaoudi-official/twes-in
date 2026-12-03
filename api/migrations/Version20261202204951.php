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
 * A tax keeps the accounts the accountant posts it to, on a sale and on a purchase, as the company's chart writes them.
 * None is shipped: every tax starts without, and the accounting files carry them only where the company asks.
 */
final class Version20261202204951 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A tax component keeps the accounts it is posted to on sales and on purchases.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tax_component ADD sales_account VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE tax_component ADD purchases_account VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tax_component DROP sales_account');
        $this->addSql('ALTER TABLE tax_component DROP purchases_account');
    }
}
