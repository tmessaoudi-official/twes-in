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
 * The picture behind a floor's drawing is one of the company's files, held by a foreign key as every other column naming
 * a file is: the bin finds it by that key and lets it go with its floor. No screen sets one yet, so an id naming no file
 * was sent by hand and shows nothing: it goes, with the width that is never kept without it.
 */
final class Version20261222000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A floor\'s plan image is a file of the company.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE venue_area SET image_file_id = NULL, image_metres_wide = NULL WHERE image_file_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM file f WHERE f.id = venue_area.image_file_id AND f.company_id = venue_area.company_id)');
        $this->addSql('ALTER TABLE venue_area ADD CONSTRAINT fk_venue_area_image_file FOREIGN KEY (image_file_id) REFERENCES file (id) NOT DEFERRABLE'); // contract: no screen of any release sets this column, so the one before never writes an id this refuses
        $this->addSql('CREATE INDEX idx_venue_area_image_file ON venue_area (image_file_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_venue_area_image_file');
        $this->addSql('ALTER TABLE venue_area DROP CONSTRAINT fk_venue_area_image_file');
    }
}
