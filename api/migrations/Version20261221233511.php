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
 * The sign-in with a passkey alone goes off with the authenticator or the last passkey it stands on. An account that lost
 * one before that was so has the switch still on, doing nothing until another is set up: off here too. The release before
 * this one refuses the same sign-in either way.
 */
final class Version20261221233511 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'user: the sign-in with a passkey alone is off where what it stands on has gone';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE "user" SET passkey_sign_in = false
            WHERE passkey_sign_in AND (
                totp_secret IS NULL OR totp_confirmed_at IS NULL
                OR NOT EXISTS (SELECT 1 FROM passkey WHERE passkey.user_id = "user".id AND discoverable IS DISTINCT FROM false)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Nothing to give back: which accounts had it on is not kept, and none of them could sign in with it.
    }
}
