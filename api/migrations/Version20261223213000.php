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
 * A moment promised with a request, or the cause of a stop, belongs to that request or that stop alone. The release before,
 * started again on this schema when an update is taken back, writes the one and does not know the other, which would then
 * answer for the next request: an account deleted on the date of a deletion its owner had cancelled. The database forgets
 * what is left behind; a release that writes both keeps what it writes.
 */
final class Version20261223213000 extends AbstractMigration
{
    /** Table, the column the release before writes, the one it leaves behind. */
    private const array PROMISES = [
        ['"user"', 'deletion_requested_at', 'deletion_final_at'],
        ['company', 'closed_down_at', 'reopen_until'],
        ['attachment', 'removed_at', 'undoable_until'],
        ['product_photo', 'removed_at', 'undoable_until'],
    ];

    /** A stop's cause goes once the schedule is taken up again, never when it is paused. */
    private const array CAUSES = ['recurring_invoice', 'recurring_expense'];

    public function getDescription(): string
    {
        return 'What is kept with a request goes with it, whichever release takes the request back.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.forget_left_behind() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
            BEGIN
                RETURN jsonb_populate_record(NEW, jsonb_build_object(TG_ARGV[0], NULL));
            END
            $$
            SQL);
        foreach (self::PROMISES as [$table, $asked, $kept]) {
            $this->addSql(\sprintf('CREATE TRIGGER forget_left_behind BEFORE UPDATE OF %2$s ON %1$s FOR EACH ROW WHEN (NEW.%2$s IS DISTINCT FROM OLD.%2$s AND NEW.%3$s IS NOT DISTINCT FROM OLD.%3$s AND OLD.%3$s IS NOT NULL) EXECUTE FUNCTION public.forget_left_behind(%3$s)', $table, $asked, $kept)); // contract: refuses no row, it empties a column the release before does not know
        }
        foreach (self::CAUSES as $table) {
            $this->addSql(\sprintf('CREATE TRIGGER forget_left_behind BEFORE UPDATE OF paused ON %s FOR EACH ROW WHEN (NOT NEW.paused AND NEW.stopped_by IS NOT NULL) EXECUTE FUNCTION public.forget_left_behind(stopped_by)', $table)); // contract: refuses no row, it empties a column the release before does not know
        }
    }

    public function down(Schema $schema): void
    {
        foreach ([...self::CAUSES, ...array_column(self::PROMISES, 0)] as $table) {
            $this->addSql(\sprintf('DROP TRIGGER forget_left_behind ON %s', $table));
        }
        $this->addSql('DROP FUNCTION public.forget_left_behind()');
    }
}
