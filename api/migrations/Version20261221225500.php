<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Intl\Currencies;

/**
 * A delivery note line keeps what its quote line's discount took off it, from the note's validation or cancellation on.
 * The notes validated or cancelled before are given what they read until now: the quote line's rate, or their share of its
 * amount in the order the notes were made, never more than the line comes to. The release before this one reads neither
 * column, and a note it validates keeps nothing, which reads as a draft's share does.
 */
final class Version20261221225500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'delivery_note_line: the discount a validated note\'s line keeps from its quote line';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_note_line ADD discount_rate NUMERIC(6, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE delivery_note_line ADD discount_amount NUMERIC(14, 3) DEFAULT NULL');
        $this->addSql(\sprintf(<<<'SQL'
            WITH delivered AS (
                SELECT l.id, l.quantity, l.unit_price_net, n.status, q.quantity AS ordered, q.discount_rate, q.discount_amount,
                    CASE WHEN n.status = 'cancelled' THEN 0 ELSE coalesce(
                        sum(l.quantity) FILTER (WHERE n.status <> 'cancelled')
                            OVER (PARTITION BY l.source_quote_line_id ORDER BY n.id, l.id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),
                        0) END AS before,
                    %s AS decimals
                FROM delivery_note_line l
                JOIN delivery_note n ON n.id = l.delivery_note_id
                JOIN company c ON c.id = l.company_id
                JOIN quote_line q ON q.id = l.source_quote_line_id
                WHERE q.discount_rate IS NOT NULL OR q.discount_amount > 0
            ), due AS (
                SELECT d.*,
                    CASE WHEN before >= ordered THEN discount_amount ELSE round(discount_amount * before / ordered, decimals) END AS due_before,
                    CASE WHEN before + quantity >= ordered THEN discount_amount ELSE round(discount_amount * (before + quantity) / ordered, decimals) END AS due_after
                FROM delivered d
            )
            UPDATE delivery_note_line l SET
                discount_rate = due.discount_rate,
                discount_amount = CASE WHEN due.discount_rate IS NULL THEN greatest(0, least(due_after - due_before, round(due.quantity * due.unit_price_net, decimals))) END
            FROM due
            WHERE due.id = l.id AND due.status <> 'draft'
            SQL, self::decimals()));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE delivery_note_line DROP discount_amount');
        $this->addSql('ALTER TABLE delivery_note_line DROP discount_rate');
    }

    /** The decimals of the company's currency, as the application rounds money (`IntlCurrencyScales`), written as SQL. */
    private static function decimals(): string
    {
        $codes = [];
        foreach (Currencies::getCurrencyCodes() as $code) {
            $codes[Currencies::getFractionDigits($code)][] = "'".$code."'";
        }
        unset($codes[2]);
        $cases = '';
        foreach ($codes as $digits => $those) {
            $cases .= \sprintf(' WHEN c.currency IN (%s) THEN %d', implode(', ', $those), $digits);
        }

        return 'CASE'.$cases.' ELSE 2 END';
    }
}
