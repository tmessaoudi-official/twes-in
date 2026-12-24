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
 * A photo from the lent phone is kept once taken, until its wait ends, so the computer may ask for it once more when the
 * answer was lost. A release before counts it among those waiting, which only asks the phone to wait for a place.
 */
final class Version20261224002500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'scan_photo.taken_at: when the computer first took a phone\'s photo.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scan_photo ADD taken_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scan_photo DROP taken_at');
    }
}
