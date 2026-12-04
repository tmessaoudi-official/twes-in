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
 * A line of an order to a vendor may receive more than was ordered, up to the company's tolerance above it
 * (purchase_receipt.over_receipt_tolerance_percent), which the order itself holds: the database keeps the rest of the
 * line's rule and no longer caps what was received at what was ordered.
 */
final class Version20261203185909 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An order line may receive above its quantity, within the company\'s tolerance';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE purchase_order_line DROP CONSTRAINT chk_purchase_order_line_values');
        $this->addSql('ALTER TABLE purchase_order_line ADD CONSTRAINT chk_purchase_order_line_values CHECK (quantity > 0 AND received >= 0 AND (unit_price_net IS NULL OR unit_price_net >= 0))'); // contract: the rule dropped above less « received <= quantity », so weaker: every row the release before writes passes it
    }

    public function down(Schema $schema): void
    {
        // A line received above its quantity since stays as it is; only new rows are held to the old cap again.
        $this->addSql('ALTER TABLE purchase_order_line DROP CONSTRAINT chk_purchase_order_line_values');
        $this->addSql('ALTER TABLE purchase_order_line ADD CONSTRAINT chk_purchase_order_line_values CHECK (quantity > 0 AND received >= 0 AND received <= quantity AND (unit_price_net IS NULL OR unit_price_net >= 0)) NOT VALID');
    }
}
