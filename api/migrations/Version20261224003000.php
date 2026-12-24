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
 * An invoice line may bill goods an earlier invoice, credited since, already took out of stock: the line they left with,
 * whether this one takes them as already out, and how much of it that covered when it was issued. The release before
 * writes none of the three: a line it saves is one whose goods leave with it.
 */
final class Version20261224003000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'invoice_line: the line its goods left with, whether they are already out, and how much was at issue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice_line ADD left_with_line_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE invoice_line ADD already_out BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE invoice_line ADD already_out_quantity NUMERIC(14, 3) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_invoice_line_left_with_line ON invoice_line (left_with_line_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_invoice_line_left_with_line');
        $this->addSql('ALTER TABLE invoice_line DROP already_out_quantity');
        $this->addSql('ALTER TABLE invoice_line DROP already_out');
        $this->addSql('ALTER TABLE invoice_line DROP left_with_line_id');
    }
}
