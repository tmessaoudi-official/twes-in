<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\DataHealth\Infrastructure;

use App\DataHealth\Application\DataFinding;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A numbered document type's numbers, read without a gap in each series: every context numbering through
 * `AllocateNumber` hands its own documents here, so the rule is written once and each context names only its table.
 *
 * A number is read by its series' format, its own day and its establishment's code, as `NumberFormat::render` prints it:
 * the sequence is what stands between what comes before it and what comes after, never the number's last digits, which
 * take in a period printed right before it. What the format in force does not print was numbered under an earlier one,
 * whose sequence cannot be told: it is not checked, rather than reported every night for a gap it does not have, and a
 * jump over as many of them as it misses is theirs, where a format was changed and put back.
 *
 * Each series' numbers, month by month, follow one another, or start again at one where a month begins: read from the
 * documents, not from the series' reset as it stands today, which may have been revised since (yearly to monthly) and
 * would then see a gap at every month the earlier numbers ran through. The first number may be any, where the company
 * continued a sequence begun elsewhere. An operator may allow an earlier day within the period a series counts in, so
 * a number also follows the one before it wherever that one stands in the same period: only a series starting again
 * each month never goes back into another.
 */
final readonly class SeriesGaps
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param string $documents a query of the context's own numbered documents, naming `company_id`, `establishment_id`,
     *                          `document_type` (the series' type), `number`, `issue_date` and `id`
     *
     * @return iterable<DataFinding>
     */
    public function findings(string $check, string $documents): iterable
    {
        $rows = $this->connection->iterateAssociative(<<<SQL
            WITH documents AS ({$documents}),
            printed AS (
                SELECT d.company_id, d.establishment_id, d.document_type, d.number, d.issue_date, d.id, s.reset_period,
                       replace(replace(replace(replace(s.format,
                           '{YYYY}', to_char(d.issue_date, 'YYYY')), '{YY}', to_char(d.issue_date, 'YY')),
                           '{MM}', to_char(d.issue_date, 'MM')), '{EST}', e.code) AS format
                FROM documents d
                JOIN numbering_series s ON s.establishment_id = d.establishment_id AND s.document_type = d.document_type AND s.is_default
                JOIN establishment e ON e.id = d.establishment_id
                WHERE d.number IS NOT NULL
            ),
            around AS (
                SELECT p.*,
                       substring(p.format FROM '^(.*)\\{SEQ') AS before,
                       substring(p.format FROM '\\{SEQ[^}]*\\}(.*)$') AS after,
                       COALESCE(substring(p.format FROM '\\{SEQ:([0-9]+)\\}')::int, 1) AS padding
                FROM printed p
            ),
            cut AS (
                SELECT a.*,
                       CASE WHEN starts_with(a.number, a.before) AND right(a.number, length(a.after)) = a.after
                                 AND length(a.number) > length(a.before) + length(a.after)
                            THEN substr(a.number, length(a.before) + 1, length(a.number) - length(a.before) - length(a.after))
                       END AS digits
                FROM around a
            ),
            sequenced AS (
                SELECT c.company_id, c.establishment_id, c.document_type, c.number, c.issue_date, c.id,
                       -- The period the series counts in, null where it starts again each month and so never goes back.
                       CASE c.reset_period WHEN 'monthly' THEN NULL WHEN 'yearly' THEN date_part('year', c.issue_date) ELSE 0 END AS period,
                       -- Padded with zeros to its width, and past it never beginning with one.
                       CASE WHEN c.digits ~ '^[0-9]+$' AND (length(c.digits) = c.padding OR (length(c.digits) > c.padding AND c.digits !~ '^0'))
                            THEN c.digits::numeric
                       END AS sequence
                FROM cut c
            ),
            numbered AS (
                SELECT q.*,
                       LAG(q.sequence) OVER issued AS previous,
                       LAG(q.issue_date) OVER issued AS previous_day
                FROM sequenced q
                WHERE q.sequence IS NOT NULL
                WINDOW issued AS (PARTITION BY q.company_id, q.establishment_id, q.document_type ORDER BY date_trunc('month', q.issue_date), q.sequence, q.id)
            )
            SELECT n.company_id, n.establishment_id, n.document_type, n.number, n.previous
            FROM numbered n
            WHERE n.previous IS NOT NULL AND n.sequence <> n.previous + 1
              AND NOT (n.sequence = 1 AND date_trunc('month', n.issue_date) <> date_trunc('month', n.previous_day))
              AND NOT EXISTS (
                  SELECT 1 FROM sequenced f
                  WHERE f.establishment_id = n.establishment_id AND f.document_type = n.document_type
                    AND f.period = n.period AND f.sequence = n.sequence - 1
              )
              AND (
                  SELECT COUNT(*) FROM sequenced u
                  WHERE u.sequence IS NULL AND u.establishment_id = n.establishment_id AND u.document_type = n.document_type
                    AND u.issue_date BETWEEN LEAST(n.previous_day, n.issue_date) AND GREATEST(n.previous_day, n.issue_date)
              ) < CASE WHEN n.sequence > n.previous THEN n.sequence - n.previous - 1 ELSE GREATEST(n.sequence - 1, 1) END
            ORDER BY n.company_id, n.establishment_id, n.document_type, n.issue_date, n.number
            SQL);
        foreach ($rows as $row) {
            yield new DataFinding($check, Uuid::fromString(Rows::text($row['company_id'])), \sprintf(
                '%s %s of establishment %s does not follow %s',
                Rows::text($row['document_type']),
                Rows::text($row['number']),
                Rows::text($row['establishment_id']),
                Rows::text($row['previous']),
            ));
        }
    }
}
