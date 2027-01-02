<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure;

use App\Records\Application\Merge\CrossedRows;
use App\Records\Application\RecordLink;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordUse;
use App\Records\Application\RemovalConflict;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Records\Domain\ValueObject\RemovalState;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Uid\Uuid;

/**
 * Takes each row a merge touched, and every one that would meet it, back to the two records it named before any merge
 * still to be undone, then makes those merges again but the one undone, as `DbalRecordStore::moveTo` makes them: a row of
 * the record merged away moves to the one kept, or is dropped where a twin stands. Only what comes out otherwise is written.
 *
 * @phpstan-type Merge array{id: string, column: 0|1, kept: string, merged: list<string>}
 * @phpstan-type Note array{merge: int, column: 0|1, from: string, to: string}
 * @phpstan-type Row array{held: array<string, mixed>, copy: string|null, holder: int|null, place: array{string, string}, meets: string, notes: list<Note>}
 * @phpstan-type Outcome array{holder: int|null, place: array{string, string}, notes: list<Note>}
 */
final readonly class DbalCrossedRows implements CrossedRows
{
    /** The step a merge copies the twins it drops at, `DbalRecordStore::OWNED_STEP`. */
    private const int DROPPED_STEP = 1;

    public function __construct(private Connection $connection)
    {
    }

    public function replayWithout(Uuid $companyId, Uuid $undoneId, RecordReference $one, RecordReference $other): int
    {
        foreach ([$one, $other] as $link) {
            if (RecordLink::Id !== $link->link || $link->table !== $one->table || null !== $link->whereColumn || null !== $link->movesWhereColumn || null !== $link->parentTable || null !== $link->rankColumn) {
                throw new \LogicException(\sprintf('%s.%s: only a row that links two records and says nothing else is made again.', $link->table, $link->column));
            }
        }
        $links = [$one, $other];
        $merges = $this->merges($companyId, $links);
        $undone = array_find_key($merges, static fn (array $merge): bool => $undoneId->toRfc4122() === $merge['id']);
        if (null === $undone || 1 === \count($merges)) {
            return 0;
        }
        $rows = $this->rows($companyId, $undoneId, $links, $merges);
        if ([] === $rows) {
            return 0;
        }
        $outcomes = $this->replayed($rows, $merges, $undone, RecordUse::Owned === $links[$merges[$undone]['column']]->onDelete);
        $changed = array_filter($outcomes, static fn (array $outcome, string $id): bool => $outcome !== ['holder' => $rows[$id]['holder'], 'place' => $rows[$id]['place'], 'notes' => $rows[$id]['notes']], \ARRAY_FILTER_USE_BOTH);
        $this->write($companyId, $links, $merges, $rows, $changed);

        return \count(array_filter($changed, static fn (array $outcome, string $id): bool => $undone === $rows[$id]['holder'] && null === $outcome['holder'] && [] !== $outcome['notes'], \ARRAY_FILTER_USE_BOTH));
    }

    /**
     * The merges of either subject still to be undone, in the order they were made, each held so that its own undo running
     * meanwhile is waited for.
     *
     * @param array{RecordReference, RecordReference} $links
     *
     * @return list<Merge>
     */
    private function merges(Uuid $companyId, array $links): array
    {
        return \array_map(static fn (array $merge): array => [
            'id' => Rows::text($merge['id']),
            'column' => $links[0]->subject === $merge['subject'] ? 0 : 1,
            'kept' => Rows::text($merge['kept']),
            'merged' => \array_map(static fn (mixed $item): string => Rows::text(Rows::row($item)['id'] ?? null), array_values(self::decoded($merge['items']))),
        ], $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, subject, kept_id::text AS kept, items::text AS items FROM record_removal WHERE company_id = :company AND kind = :merge AND state = :pending AND subject IN (:one, :other) AND kept_id IS NOT NULL ORDER BY removed_at, id FOR SHARE',
            ['company' => $companyId->toRfc4122(), 'merge' => RemovalKind::Merge->value, 'pending' => RemovalState::Pending->value, 'one' => $links[0]->subject, 'other' => $links[1]->subject],
        ));
    }

    /**
     * The rows the merge undone moved or dropped, standing or dropped since by another, and all those that ended where
     * one of them did: no other can meet them, as merges only bring rows together. One in the bin of a delete, or that a
     * person took away, is not among them.
     *
     * @param array{RecordReference, RecordReference} $links
     * @param list<Merge>                             $merges
     *
     * @return array<string, Row> by the row's id
     */
    private function rows(Uuid $companyId, Uuid $undoneId, array $links, array $merges): array
    {
        $table = $this->connection->quoteSingleIdentifier($links[0]->table);
        [$one, $other] = \array_map(fn (RecordReference $link): string => $this->connection->quoteSingleIdentifier($link->column), $links);
        // The alias names the last record kept, whatever the merges between them.
        [$oneEnds, $otherEnds] = \array_map(fn (RecordReference $link): string => \sprintf('COALESCE((SELECT a.merged_into_id FROM %1$s a WHERE a.company_id = :company AND a.id = CAST(r.snapshot->>\'%2$s\' AS uuid)), CAST(r.snapshot->>\'%2$s\' AS uuid))', $this->connection->quoteSingleIdentifier((string) $link->subject), $link->column), $links);
        $noted = 'm.removal_id = :undone AND m.company_id = :company AND m.table_name = :table';
        $with = \sprintf("WITH dropped AS (SELECT r.id, r.removal_id, r.snapshot, %1\$s AS one, %2\$s AS other, r.removal_id = :undone OR EXISTS (SELECT 1 FROM record_merge_move m WHERE %3\$s AND m.row_id = CAST(r.snapshot->>'id' AS uuid)) AS touched FROM record_removal_row r WHERE r.company_id = :company AND r.table_name = :table AND r.step = %4\$d AND r.cleared_column IS NULL AND r.removal_id = ANY(CAST(:merges AS uuid[]))), ends AS (SELECT one, other FROM dropped WHERE touched UNION SELECT k.%5\$s, k.%6\$s FROM %7\$s k JOIN record_merge_move m ON m.row_id = k.id WHERE k.company_id = :company AND %3\$s)", $oneEnds, $otherEnds, $noted, self::DROPPED_STEP, $one, $other, $table);
        $parameters = ['company' => $companyId->toRfc4122(), 'undone' => $undoneId->toRfc4122(), 'table' => $links[0]->table, 'merges' => self::ids(array_column($merges, 'id'))];
        $at = array_flip(array_column($merges, 'id'));
        $rows = [];
        foreach ([
            ...$this->connection->fetchAllAssociative(\sprintf('%s SELECT to_jsonb(k)::text AS held, NULL AS copy, NULL AS holder, k.%2$s::text AS one, k.%3$s::text AS other FROM %4$s k WHERE k.company_id = :company AND EXISTS (SELECT 1 FROM ends e WHERE e.one = k.%2$s AND e.other = k.%3$s) ORDER BY k.id FOR UPDATE OF k', $with, $one, $other, $table), $parameters),
            ...$this->connection->fetchAllAssociative($with.' SELECT d.snapshot::text AS held, d.id::text AS copy, d.removal_id::text AS holder, d.one::text AS one, d.other::text AS other FROM dropped d JOIN ends e ON e.one = d.one AND e.other = d.other ORDER BY d.removal_id, d.id', $parameters),
        ] as $row) {
            $held = [];
            foreach (self::decoded($row['held']) as $column => $value) {
                $held[(string) $column] = $value;
            }
            $rows[Rows::text($held['id'] ?? null)] = [
                'held' => $held,
                'copy' => Rows::textOrNull($row['copy']),
                'holder' => null === $row['holder'] ? null : $at[Rows::text($row['holder'])],
                'place' => [Rows::text($held[$links[0]->column] ?? null), Rows::text($held[$links[1]->column] ?? null)],
                'meets' => Rows::text($row['one']).'/'.Rows::text($row['other']),
                'notes' => [],
            ];
        }
        $notes = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT row_id::text AS row_id, removal_id::text AS merge, column_name, from_value, to_value FROM record_merge_move WHERE company_id = :company AND table_name = :table AND removal_id = ANY(CAST(:merges AS uuid[])) AND row_id = ANY(CAST(:rows AS uuid[]))',
            ['company' => $parameters['company'], 'table' => $parameters['table'], 'merges' => $parameters['merges'], 'rows' => self::ids(array_keys($rows))],
        ) as $note) {
            $notes[Rows::text($note['row_id'])][] = ['merge' => $at[Rows::text($note['merge'])], 'column' => $links[0]->column === $note['column_name'] ? 0 : 1, 'from' => Rows::text($note['from_value']), 'to' => Rows::text($note['to_value'])];
        }
        foreach ($notes as $id => $its) {
            usort($its, static fn (array $a, array $b): int => $a['merge'] <=> $b['merge']);
            if (isset($rows[$id])) {
                $rows[$id]['notes'] = $its;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, Row> $rows
     * @param list<Merge>        $merges
     * @param bool               $owned  whether the rows are the own of the record the undo gives back
     *
     * @return array<string, Outcome>
     */
    private function replayed(array $rows, array $merges, int $undone, bool $owned): array
    {
        $outcomes = $standing = [];
        foreach ($rows as $id => $row) {
            $outcomes[$id] = ['holder' => null, 'place' => self::placeAfter($row, -1), 'notes' => []];
            $standing[implode('/', $outcomes[$id]['place'])] = $id;
        }
        $meeting = [];
        foreach ($rows as $row) {
            $meeting[$row['meets']][] = $row;
        }
        // A record given back has what was its own, whatever became since of the record kept.
        $stays = array_filter($rows, static fn (array $row): bool => null !== $row['holder'] && $undone !== $row['holder'] && !($owned && array_any($row['notes'], static fn (array $note): bool => $undone === $note['merge'])) && !self::stillMet($row, $meeting[$row['meets']], $merges));
        foreach ($merges as $at => $merge) {
            if ($undone === $at) {
                continue;
            }
            foreach ($merge['merged'] as $merged) {
                foreach ($outcomes as $id => $outcome) {
                    if (null !== $outcome['holder'] || $merged !== $outcome['place'][$merge['column']]) {
                        continue;
                    }
                    unset($standing[implode('/', $outcome['place'])]);
                    $to = self::naming($outcome['place'], $merge['column'], $merge['kept']);
                    if (isset($standing[implode('/', $to)]) || $at === ($stays[$id]['holder'] ?? null)) {
                        $outcomes[$id]['holder'] = $at;
                        continue;
                    }
                    $outcomes[$id]['place'] = $to;
                    $outcomes[$id]['notes'][] = ['merge' => $at, 'column' => $merge['column'], 'from' => $merged, 'to' => $merge['kept']];
                    $standing[implode('/', $to)] = $id;
                }
            }
        }

        return $outcomes;
    }

    /**
     * Whether the row a merge dropped this one beside is still known: where a person took that one off the record kept
     * since, this one stays dropped, or the undo of another merge would put back what they took away.
     *
     * @param Row         $dropped
     * @param list<Row>   $meeting every row that ends where it does
     * @param list<Merge> $merges
     */
    private static function stillMet(array $dropped, array $meeting, array $merges): bool
    {
        $at = $dropped['holder'] ?? throw new \LogicException('Only a row a merge dropped had a twin.');
        $place = self::naming($dropped['place'], $merges[$at]['column'], $merges[$at]['kept']);

        return array_any($meeting, static fn (array $row): bool => (null === $row['holder'] || $row['holder'] > $at) && $place === self::placeAfter($row, $at));
    }

    /**
     * The two records a row named once that merge was made, before those after it.
     *
     * @param Row $row
     *
     * @return array{string, string}
     */
    private static function placeAfter(array $row, int $merge): array
    {
        $place = $row['place'];
        foreach (array_reverse($row['notes']) as $note) {
            if ($note['merge'] > $merge) {
                $place = self::naming($place, $note['column'], $note['from']);
            }
        }

        return $place;
    }

    /**
     * @param array{string, string} $place
     * @param 0|1                   $column
     *
     * @return array{string, string}
     */
    private static function naming(array $place, int $column, string $record): array
    {
        return 0 === $column ? [$record, $place[1]] : [$place[0], $record];
    }

    /**
     * @param array{RecordReference, RecordReference} $links
     * @param list<Merge>                             $merges
     * @param array<string, Row>                      $rows
     * @param array<string, Outcome>                  $changed
     */
    private function write(Uuid $companyId, array $links, array $merges, array $rows, array $changed): void
    {
        if ([] === $changed) {
            return;
        }
        $company = ['company' => $companyId->toRfc4122()];
        $table = $this->connection->quoteSingleIdentifier($links[0]->table);
        $was = array_intersect_key($rows, $changed);
        $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))', $table), [...$company, 'ids' => self::ids(array_keys(array_filter($was, static fn (array $row): bool => null === $row['copy'])))]);
        $this->connection->executeStatement('DELETE FROM record_removal_row WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))', [...$company, 'ids' => self::ids(array_values(array_filter(array_column($was, 'copy'), \is_string(...))))]);
        $this->connection->executeStatement('DELETE FROM record_merge_move WHERE company_id = :company AND table_name = :table AND row_id = ANY(CAST(:ids AS uuid[])) AND removal_id = ANY(CAST(:merges AS uuid[]))', [...$company, 'table' => $links[0]->table, 'ids' => self::ids(array_keys($changed)), 'merges' => self::ids(array_column($merges, 'id'))]);

        $columns = \array_map(Rows::text(...), $this->connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table AND is_generated = 'NEVER'", ['table' => $links[0]->table]));
        $stands = $dropped = $notes = [];
        foreach ($changed as $id => $outcome) {
            $held = [...$rows[$id]['held'], $links[0]->column => $outcome['place'][0], $links[1]->column => $outcome['place'][1]];
            if (null === $outcome['holder']) {
                // By the columns it was copied with that the table still has, as one added since takes its default.
                $stands[implode(', ', \array_map($this->connection->quoteSingleIdentifier(...), array_values(array_intersect(array_keys($held), $columns))))][] = $held;
            } else {
                $dropped[] = ['merge' => $merges[$outcome['holder']]['id'], 'held' => $held];
            }
            foreach ($outcome['notes'] as $note) {
                $notes[] = ['merge' => $merges[$note['merge']]['id'], 'column' => $links[$note['column']]->column, 'row' => $id, 'from' => $note['from'], 'to' => $note['to'], 'held' => $held];
            }
        }
        try {
            foreach ($stands as $named => $held) {
                $this->connection->executeStatement(\sprintf('INSERT INTO %1$s (%2$s) SELECT %2$s FROM jsonb_populate_recordset(NULL::%1$s, CAST(:rows AS jsonb))', $table, $named), ['rows' => json_encode($held, \JSON_THROW_ON_ERROR)]);
            }
        } catch (UniqueConstraintViolationException $twice) {
            throw new RemovalConflict($links[0]->table, $twice);
        }
        $this->connection->executeStatement(
            \sprintf('INSERT INTO record_removal_row (id, removal_id, company_id, table_name, step, snapshot) SELECT gen_random_uuid(), d.merge, :company, :table, %d, d.held FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS d(merge uuid, held jsonb)', self::DROPPED_STEP),
            [...$company, 'table' => $links[0]->table, 'rows' => json_encode($dropped, \JSON_THROW_ON_ERROR)],
        );
        $this->connection->executeStatement(
            'INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value, snapshot) SELECT gen_random_uuid(), n.merge, :company, :table, n."column", n."row", n."from", n."to", n.held FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS n(merge uuid, "column" text, "row" uuid, "from" text, "to" text, held jsonb)',
            [...$company, 'table' => $links[0]->table, 'rows' => json_encode($notes, \JSON_THROW_ON_ERROR)],
        );
    }

    /** @return array<mixed> */
    private static function decoded(mixed $json): array
    {
        return Rows::row(json_decode(Rows::text($json), true, flags: \JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $ids */
    private static function ids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
