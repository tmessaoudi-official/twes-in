<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure;

use App\Files\Infrastructure\Doctrine\UnnamedFiles;
use App\Records\Application\Merge\CopiedRows;
use App\Records\Application\Merge\FollowedMerge;
use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\Merge\MergeConflict;
use App\Records\Application\Merge\PartedTwin;
use App\Records\Application\MergedAway;
use App\Records\Application\RecordLink;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordStore;
use App\Records\Application\RecordSubject;
use App\Records\Application\RecordUse;
use App\Records\Application\RemovalConflict;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Records\Domain\ValueObject\RemovalState;
use App\Shared\Infrastructure\Doctrine\HeldTree;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Uid\Uuid;

/**
 * The records engine in plain SQL, since it reads and moves rows of tables it knows only by the modules' declarations.
 * Every statement names the company itself: plain SQL escapes the company filter. Every name written into SQL was
 * checked when declared and is quoted here as well.
 *
 * A row is copied by the very statement that deletes it (`DELETE … RETURNING` into the copy), and goes back through
 * `jsonb_populate_record` with the columns it was copied with that the table still has, so a column added within the
 * day takes its default.
 */
final readonly class DbalRecordStore implements RecordStore, MergeChanges, CopiedRows
{
    /** The records a removal takes come back first; what belongs to them, which names them, after; what belongs to that, last. */
    private const int RECORD_STEP = 0;
    private const int OWNED_STEP = 1;
    private const int BELOW_STEP = 2;
    /**
     * A link the delete emptied, copied as its row's id and the value it held: written back once everything else stands.
     * Its own step and its `cleared_column` keep it out of the rows put back whole, and the release before this one,
     * which inserts every copied row whole, is refused on it (the copy has no company) and so restores nothing half.
     */
    private const int CLEARED_STEP = 3;

    /** The table an erasure copies what it takes into (`Erasure`), whose undo puts it back as the bin's does. */
    private const string ERASED = 'data_erasure_row';
    /** Every table holding whole rows to be put back later, and what tells one of those from a link's old value. */
    private const array COPIES = ['record_removal_row' => 'cleared_column IS NULL', self::ERASED => "kind = 'row'"];

    /** What took the rows each of those tables holds, a delete or an erasure. */
    private const array TAKEN_BY = ['record_removal_row' => 'removal_id', self::ERASED => 'erasure_id'];

    /** Copies the rows a statement named `gone` returns under the removal, at the step given. */
    private const string COPY = 'INSERT INTO record_removal_row (id, removal_id, company_id, table_name, step, snapshot) SELECT gen_random_uuid(), :removal, :company, :table, %d, to_jsonb(gone) FROM gone';

    public function __construct(private Connection $connection, private UnnamedFiles $unnamedFiles)
    {
    }

    public function lockedLabels(Uuid $companyId, RecordSubject $subject, array $ids): array
    {
        return $this->labelled($companyId, $subject, $ids, ' FOR UPDATE');
    }

    public function labels(Uuid $companyId, RecordSubject $subject, array $ids): array
    {
        return $this->labelled($companyId, $subject, $ids, '');
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return array<string, string>
     */
    private function labelled(Uuid $companyId, RecordSubject $subject, array $ids, string $lock): array
    {
        $columns = \array_map(fn (string $column): string => \sprintf('CAST(s.%s AS text)', $this->name($column)), $subject->labelColumns);
        $join = '';
        if (null !== $subject->labelTable && null !== $subject->labelKey) {
            $columns = [...$columns, ...\array_map(fn (string $column): string => \sprintf('CAST(l.%s AS text)', $this->name($column)), $subject->labelTableColumns)];
            $join = \sprintf(' LEFT JOIN %s l ON l.company_id = s.company_id AND l.id = s.%s', $this->name($subject->labelTable), $this->name($subject->labelKey));
            if (null !== $subject->labelNextTable && null !== $subject->labelNextKey) {
                $columns = [...$columns, ...\array_map(fn (string $column): string => \sprintf('CAST(n.%s AS text)', $this->name($column)), $subject->labelNextColumns)];
                $join .= \sprintf(' LEFT JOIN %s n ON n.company_id = s.company_id AND n.id = l.%s', $this->name($subject->labelNextTable), $this->name($subject->labelNextKey));
            }
        }
        [$scope, $scoped] = $this->scope($subject, 's.');
        // In the ids' order, so that two deletes of the same records never lock them crosswise. FOR UPDATE, not FOR NO KEY
        // UPDATE: a row written meanwhile with a foreign key to a record (a barcode, a photo) takes FOR KEY SHARE on it,
        // waits for this delete and then fails, so nothing belonging to the record escapes its copy. Only the record is
        // locked, never the row its label is read from.
        $rows = $this->connection->fetchAllAssociative(
            \sprintf("SELECT s.id::text AS id, concat_ws(' ', %s) AS label FROM %s s%s WHERE s.company_id = :company AND s.id = ANY(CAST(:ids AS uuid[]))%s ORDER BY s.id%s", implode(', ', $columns), $this->name($subject->table), $join, $scope, '' === $lock ? '' : $lock.' OF s'),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($ids), ...$scoped],
        );
        $labels = [];
        foreach ($rows as $row) {
            $labels[self::text($row['id'])] = self::text($row['label']);
        }

        return $labels;
    }

    public function uses(Uuid $companyId, array $ids, array $references): array
    {
        $uses = [];
        foreach ($references as $reference) {
            [$naming, $parameters, $named] = $this->naming($reference, $companyId, $ids);
            // A row of the records' own table that goes in the same delete names nothing any more: a category goes with
            // the subcategory chosen beside it. Its foreign key is checked once the one statement has deleted both.
            if ($reference->table === $reference->subject && null === $reference->belowTable && RecordLink::Id === $reference->link) {
                $naming .= ' AND NOT (id = ANY(CAST(:ids AS uuid[])))';
            }
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT %1$s AS id, count(*)::int AS rows FROM %2$s WHERE %3$s GROUP BY 1', $named, $this->name($reference->table), $naming),
                $parameters,
            );
            foreach ($rows as $row) {
                $count = $row['rows'];
                $uses[self::text($row['id'])][] = ['table' => $reference->table, 'column' => $reference->column, 'count' => \is_int($count) ? $count : throw new \LogicException('A count reads as an integer.')];
            }
        }

        return $uses;
    }

    public function remove(Uuid $companyId, Uuid $removalId, RecordSubject $subject, array $ids, array $owned): void
    {
        // What belongs to the records first, a step after them, so that the restore puts it back once they stand again; and
        // what belongs to that before it, a step later still, or its foreign key would cascade it away uncopied.
        usort($owned, static fn (RecordReference $a, RecordReference $b): int => (null !== $b->belowTable) <=> (null !== $a->belowTable));
        foreach ($owned as $reference) {
            [$naming, $parameters] = $this->naming($reference, $companyId, $ids);
            $this->connection->executeStatement(
                \sprintf('WITH gone AS (DELETE FROM %s WHERE %s RETURNING *) '.self::COPY, $this->name($reference->table), $naming, null === $reference->belowTable ? self::OWNED_STEP : self::BELOW_STEP),
                [...$parameters, 'removal' => $removalId->toRfc4122(), 'table' => $reference->table],
            );
        }
        [$scope, $scoped] = $this->scope($subject, '');
        $copied = $this->connection->executeStatement(
            \sprintf('WITH gone AS (DELETE FROM %s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))%s RETURNING *) '.self::COPY, $this->name($subject->table), $scope, self::RECORD_STEP),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($ids), 'removal' => $removalId->toRfc4122(), 'table' => $subject->table, ...$scoped],
        );
        if ($copied !== \count($ids)) {
            throw new \LogicException(\sprintf('%d rows of %s were asked for and %d copied: the delete stops rather than lose one.', \count($ids), $subject->table, $copied));
        }
    }

    public function clear(Uuid $companyId, Uuid $removalId, array $ids, array $cleared): array
    {
        $emptied = [];
        foreach ($cleared as $reference) {
            // A row placed on one belonging to the record (a location drawn on a floor's spot) is emptied through that row.
            if (RecordLink::Id !== $reference->link || (null !== $reference->belowTable && RecordUse::Placed !== $reference->onDelete) || null !== $reference->whereColumn) {
                throw new \LogicException(\sprintf('%s.%s: only a column holding a record\'s id, or one placing a row on a row of the record, is emptied by its delete.', $reference->table, $reference->column));
            }
            [$naming, $parameters] = $this->naming($reference, $companyId, $ids);
            // A row of the records' own table going in the same delete keeps its link in its own copy, put back with it.
            if ($reference->table === $reference->subject) {
                $naming .= ' AND NOT (id = ANY(CAST(:ids AS uuid[])))';
            }
            $count = $this->connection->executeStatement(
                \sprintf("WITH gone AS (UPDATE %1\$s SET %2\$s = NULL%3\$s WHERE %4\$s RETURNING id, OLD.%2\$s AS value) INSERT INTO record_removal_row (id, removal_id, company_id, table_name, step, snapshot, cleared_column) SELECT gen_random_uuid(), :removal, :company, :table, %5\$d, jsonb_build_object('id', gone.id, 'value', gone.value), :column FROM gone", $this->name($reference->table), $this->name($reference->column), $this->versioned($reference->table, ''), $naming, self::CLEARED_STEP),
                [...$parameters, 'removal' => $removalId->toRfc4122(), 'table' => $reference->table, 'column' => $reference->column],
            );
            if ($count > 0) {
                $emptied[] = ['table' => $reference->table, 'column' => $reference->column, 'count' => (int) $count];
            }
        }

        return $emptied;
    }

    public function restore(Uuid $companyId, Uuid $removalId): array
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'removal' => $removalId->toRfc4122()];
        $table = null;
        // A savepoint, so that the transaction of the request survives a refusal and answers it.
        $this->connection->beginTransaction();
        try {
            $groups = $this->connection->fetchAllAssociative(
                'SELECT step, table_name FROM record_removal_row WHERE removal_id = :removal AND company_id = :company AND cleared_column IS NULL GROUP BY step, table_name ORDER BY step',
                $parameters,
            );
            $records = null;
            foreach ($groups as $group) {
                $table = self::text($group['table_name']);
                $step = \is_int($group['step']) ? $group['step'] : throw new \LogicException('A copied row names its step.');
                if (self::RECORD_STEP === $step) {
                    $records = $table;
                }
                $columns = \array_map(fn (mixed $column): string => $this->name(self::text($column)), $this->connection->fetchFirstColumn(
                    'SELECT c.column_name FROM information_schema.columns c WHERE c.table_schema = current_schema() AND c.table_name = :table AND c.is_generated = \'NEVER\' AND EXISTS (SELECT 1 FROM record_removal_row d CROSS JOIN LATERAL jsonb_object_keys(d.snapshot) AS k(name) WHERE d.removal_id = :removal AND d.company_id = :company AND d.table_name = :table AND d.step = :step AND d.cleared_column IS NULL AND k.name = c.column_name) ORDER BY c.ordinal_position',
                    [...$parameters, 'table' => $table, 'step' => $step],
                ));
                $this->connection->executeStatement(
                    \sprintf('INSERT INTO %1$s (%2$s) SELECT %3$s FROM record_removal_row d CROSS JOIN LATERAL jsonb_populate_record(NULL::%1$s, d.snapshot) AS r WHERE d.removal_id = :removal AND d.company_id = :company AND d.table_name = :table AND d.step = :step AND d.cleared_column IS NULL', $this->name($table), implode(', ', $columns), implode(', ', \array_map(static fn (string $column): string => 'r.'.$column, $columns))),
                    [...$parameters, 'table' => $table, 'step' => $step],
                );
            }
            $left = $this->writeBack($companyId, $removalId, $records);
            $this->connection->executeStatement('DELETE FROM record_removal_row WHERE removal_id = :removal AND company_id = :company', $parameters);
            $this->connection->commit();

            return $left;
        } catch (UniqueConstraintViolationException|ForeignKeyConstraintViolationException|NotNullConstraintViolationException $inTheWay) {
            $this->connection->rollBack();

            throw new RemovalConflict($table ?? 'record_removal_row', $inTheWay);
        } catch (\Throwable $failure) {
            $this->connection->rollBack();

            throw $failure;
        }
    }

    /**
     * Writes back each link the delete emptied, in a stable order, where its row is still there and the link still empty:
     * one set since stays as it was set. A record under another of its kind is not put back under one that now sits
     * below it, which would make a loop; each check reads the links already written back.
     *
     * @return list<array{table: string, column: string, count: int}> the links left, by table and column
     */
    private function writeBack(Uuid $companyId, Uuid $removalId, ?string $records): array
    {
        $company = $companyId->toRfc4122();
        $left = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT table_name, cleared_column, snapshot->>'id' AS id, snapshot->>'value' AS value FROM record_removal_row WHERE removal_id = :removal AND company_id = :company AND cleared_column IS NOT NULL ORDER BY table_name, cleared_column, snapshot->>'id'",
            ['company' => $company, 'removal' => $removalId->toRfc4122()],
        ) as $row) {
            $table = self::text($row['table_name']);
            $column = self::text($row['cleared_column']);
            $id = self::text($row['id']);
            $value = self::text($row['value']);
            $name = $this->name($table);
            $link = $this->name($column);
            $loop = $table === $records && true === $this->connection->fetchOne(
                \sprintf('WITH RECURSIVE above(id, depth) AS (SELECT CAST(:value AS uuid), 0 UNION ALL SELECT h.%2$s, above.depth + 1 FROM %1$s h JOIN above ON h.id = above.id WHERE h.company_id = :company AND h.%2$s IS NOT NULL AND above.depth < 1000) SELECT EXISTS (SELECT 1 FROM above WHERE id = CAST(:id AS uuid))', $name, $link),
                ['company' => $company, 'value' => $value, 'id' => $id],
            );
            $written = $loop ? 0 : $this->connection->executeStatement(
                \sprintf('UPDATE %1$s SET %2$s = CAST(:value AS %3$s)%4$s WHERE company_id = :company AND id = CAST(:id AS uuid) AND %2$s IS NULL', $name, $link, $this->columnType($table, $column), $this->versioned($table, '')),
                ['company' => $company, 'value' => $value, 'id' => $id],
            );
            if (0 === (int) $written) {
                $key = $table.'.'.$column;
                $left[$key] ??= ['table' => $table, 'column' => $column, 'count' => 0];
                ++$left[$key]['count'];
            }
        }

        return array_values($left);
    }

    public function holdTree(Uuid $companyId, string $table): void
    {
        HeldTree::hold($this->connection, $table, $companyId);
    }

    public function descendsFrom(Uuid $companyId, Uuid $keptId, array $mergedIds, RecordReference $holding): bool
    {
        if (RecordLink::Id !== $holding->link || $holding->table !== $holding->subject) {
            throw new \LogicException(\sprintf('%s.%s does not hold a subject\'s records under one another.', $holding->table, $holding->column));
        }
        $table = $this->name($holding->table);
        $column = $this->name($holding->column);
        // Every record above the one kept, the depth bounding a loop that an earlier fault may have left.
        $found = $this->connection->fetchOne(
            \sprintf('WITH RECURSIVE above(id, depth) AS (SELECT h.%2$s, 1 FROM %1$s h WHERE h.company_id = :company AND h.id = :kept UNION ALL SELECT h.%2$s, above.depth + 1 FROM %1$s h JOIN above ON h.id = above.id WHERE h.company_id = :company AND above.depth < 1000) SELECT EXISTS (SELECT 1 FROM above WHERE id = ANY(CAST(:merged AS uuid[])))', $table, $column),
            ['company' => $companyId->toRfc4122(), 'kept' => $keptId->toRfc4122(), 'merged' => self::array($mergedIds)],
        );

        return \is_bool($found) ? $found : throw new \LogicException('An existence reads as a boolean.');
    }

    public function moveTo(Uuid $companyId, Uuid $mergeId, Uuid $keptId, Uuid $mergedId, array $moving): void
    {
        $table = null;
        // A savepoint, so that the transaction of the request survives a refusal and answers it.
        $this->connection->beginTransaction();
        try {
            foreach ($moving as $reference) {
                $table = $reference->table;
                $name = $this->name($reference->table);
                $column = $this->name($reference->column);
                $type = $this->columnType($reference->table, $reference->column);
                [$naming, $parameters] = $this->naming($reference, $companyId, [$mergedId]);
                if (null !== $reference->movesWhereColumn) {
                    [$moving, $more] = $this->moving($reference);
                    $parameters = [...$parameters, ...$more];
                    $naming .= ' AND '.$moving;
                }
                $kept = $this->value($reference, $companyId, $keptId);
                if ([] !== $reference->twinColumns) {
                    $twins = implode(' AND ', \array_map(fn (string $twin): string => \sprintf('k.%1$s IS NOT DISTINCT FROM d.%1$s', $this->name($twin)), $reference->twinColumns));
                    $this->connection->executeStatement(
                        \sprintf('WITH gone AS (DELETE FROM %1$s AS d WHERE %2$s AND EXISTS (SELECT 1 FROM %1$s AS k WHERE k.company_id = d.company_id AND k.%3$s = CAST(:kept AS %4$s) AND %5$s) RETURNING d.*) ', $name, $naming, $column, $type, $twins).\sprintf(self::COPY, self::OWNED_STEP),
                        [...$parameters, 'kept' => $kept, 'removal' => $mergeId->toRfc4122(), 'table' => $reference->table],
                    );
                }
                $this->connection->executeStatement(
                    \sprintf('WITH moved AS (UPDATE %1$s SET %2$s = CAST(:kept AS %3$s)%4$s WHERE %5$s RETURNING id, %6$s AS snapshot) INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value, snapshot) SELECT gen_random_uuid(), :merge, :company, :table, :column, id, :from, :kept, snapshot FROM moved', $name, $column, $type, $this->versioned($reference->table, ''), $naming, RecordMerge::MovesOrDrops === $reference->onMerge ? \sprintf('to_jsonb(%s)', $name) : 'CAST(NULL AS jsonb)'),
                    [...$parameters, 'kept' => $kept, 'merge' => $mergeId->toRfc4122(), 'table' => $reference->table, 'column' => $reference->column, 'from' => $this->value($reference, $companyId, $mergedId)],
                );
                if (RecordMerge::MovesOrDrops === $reference->onMerge) {
                    $this->rememberedElsewhere($companyId, $mergeId, $reference->table, $reference->column, false);
                }
                $this->documentsChanged($companyId, $mergeId, $reference->table, $reference->column, $reference, $this->value($reference, $companyId, $mergedId));
            }
            $this->connection->commit();
        } catch (UniqueConstraintViolationException $twice) {
            $this->connection->rollBack();
            throw new MergeConflict($table ?? 'record_merge_move', $twice);
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }
    }

    public function mergedAwayAmong(Uuid $companyId, RecordSubject $subject, array $ids): array
    {
        if (MergedAway::Removed === $subject->mergedAway) {
            // One a merge removed has no row to say so: the merge that took it does, until it is undone.
            return \array_map(self::text(...), $this->connection->fetchFirstColumn(
                "SELECT DISTINCT i.item->>'id' FROM record_removal r CROSS JOIN LATERAL jsonb_array_elements(r.items) AS i(item) WHERE r.company_id = :company AND r.subject = :subject AND r.kind = :merge AND r.state <> :restored AND i.item->>'id' = ANY(CAST(:ids AS text[])) ORDER BY 1",
                ['company' => $companyId->toRfc4122(), 'subject' => $subject->table, 'merge' => RemovalKind::Merge->value, 'restored' => RemovalState::Restored->value, 'ids' => self::array($ids)],
            ));
        }

        return \array_map(self::text(...), $this->connection->fetchFirstColumn(
            \sprintf('SELECT id::text FROM %s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[])) AND merged_into_id IS NOT NULL ORDER BY id', $this->name($subject->table)),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($ids)],
        ));
    }

    public function lockDocumentsToMove(Uuid $companyId, array $mergedIds, array $naming): void
    {
        foreach (self::byDocument($naming) as [$document, $reference]) {
            [$condition, $parameters] = $this->naming($reference, $companyId, $mergedIds);
            if (null !== $reference->movesWhereColumn) {
                [$moving, $more] = $this->moving($reference);
                $condition .= ' AND '.$moving;
                $parameters = [...$parameters, ...$more];
            }
            $this->lockDocuments($companyId, $document, $reference, $condition, $parameters);
        }
    }

    public function lockMovedDocuments(Uuid $companyId, Uuid $mergeId, array $naming): void
    {
        foreach (self::byDocument($naming) as [$document, $reference]) {
            $this->lockDocuments($companyId, $document, $reference, 'id IN (SELECT m.row_id FROM record_merge_move m WHERE m.removal_id = :merge AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column)', [
                'merge' => $mergeId->toRfc4122(),
                'table' => $reference->table,
                'column' => $reference->column,
            ]);
        }
    }

    public function lockMoved(Uuid $companyId, Uuid $mergeId): void
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122()];
        foreach ($this->connection->fetchAllAssociative('SELECT DISTINCT table_name, column_name FROM record_merge_move WHERE removal_id = :merge AND company_id = :company ORDER BY 1, 2', $parameters) as $moved) {
            $table = self::text($moved['table_name']);
            $column = self::text($moved['column_name']);
            $rows = 'SELECT m.row_id FROM record_merge_move m WHERE m.removal_id = :merge AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column';
            $this->connection->executeQuery(
                \sprintf('SELECT t.id FROM %1$s t WHERE t.company_id = :company AND t.id IN (%2$s) ORDER BY t.id FOR NO KEY UPDATE', $this->name($table), $rows),
                [...$parameters, 'table' => $table, 'column' => $column],
            );
        }
    }

    public function disagreeing(Uuid $companyId, RecordSubject $subject, array $ids): ?string
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'ids' => self::array($ids)];
        $table = $this->name($subject->table);
        foreach ($subject->mustAgree as $column) {
            $name = $this->name($column);
            // A JSON object agrees key by key: a number one record lacks is no disagreement. A stored empty array is none.
            $sql = 'jsonb' === $this->columnType($subject->table, $column)
                ? \sprintf("SELECT EXISTS (SELECT 1 FROM %1\$s a CROSS JOIN LATERAL jsonb_each_text(CASE WHEN jsonb_typeof(a.%2\$s) = 'object' THEN a.%2\$s ELSE '{}'::jsonb END) AS ea JOIN %1\$s b ON b.company_id = a.company_id AND b.id = ANY(CAST(:ids AS uuid[])) AND b.id <> a.id CROSS JOIN LATERAL jsonb_each_text(CASE WHEN jsonb_typeof(b.%2\$s) = 'object' THEN b.%2\$s ELSE '{}'::jsonb END) AS eb WHERE a.company_id = :company AND a.id = ANY(CAST(:ids AS uuid[])) AND ea.key = eb.key AND ea.value <> eb.value)", $table, $name)
                : \sprintf('SELECT count(DISTINCT %2$s) > 1 FROM %1$s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))', $table, $name);
            if (true === $this->connection->fetchOne($sql, $parameters)) {
                return $column;
            }
        }

        return null;
    }

    public function alias(Uuid $companyId, Uuid $mergeId, RecordSubject $subject, Uuid $keptId, array $mergedIds): void
    {
        $copied = $this->connection->executeStatement(
            \sprintf("WITH before AS (SELECT id, merged_into_id, is_active FROM %1\$s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))), aliased AS (UPDATE %1\$s AS t SET merged_into_id = CAST(:kept AS uuid), is_active = false%2\$s FROM before b WHERE t.id = b.id RETURNING t.id, b.merged_into_id, b.is_active) INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value) SELECT gen_random_uuid(), CAST(:merge AS uuid), CAST(:company AS uuid), :table, 'merged_into_id', id, merged_into_id::text, :kept FROM aliased UNION ALL SELECT gen_random_uuid(), CAST(:merge AS uuid), CAST(:company AS uuid), :table, 'is_active', id, is_active::text, 'false' FROM aliased", $this->name($subject->table), $this->versioned($subject->table, 't.')),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($mergedIds), 'kept' => $keptId->toRfc4122(), 'merge' => $mergeId->toRfc4122(), 'table' => $subject->table],
        );
        if ($copied !== 2 * \count($mergedIds)) {
            throw new \LogicException(\sprintf('%d records of %s were to be merged away and %d links noted: the merge stops rather than lose one.', \count($mergedIds), $subject->table, $copied));
        }
    }

    public function set(Uuid $companyId, Uuid $mergeId, string $table, string $column, array $rowIds, string $value): void
    {
        if ([] === $rowIds) {
            return;
        }
        // A row already holding the value is left out: nothing of it is to be put back.
        $this->connection->executeStatement(
            \sprintf('WITH before AS (SELECT id, %2$s::text AS held FROM %1$s WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[])) AND %2$s::text IS DISTINCT FROM :value), changed AS (UPDATE %1$s AS t SET %2$s = CAST(:value AS %3$s)%4$s FROM before b WHERE t.id = b.id RETURNING t.id, b.held) INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value) SELECT gen_random_uuid(), CAST(:merge AS uuid), CAST(:company AS uuid), :table, :column, id, held, :value FROM changed', $this->name($table), $this->name($column), $this->columnType($table, $column), $this->versioned($table, 't.')),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($rowIds), 'value' => $value, 'merge' => $mergeId->toRfc4122(), 'table' => $table, 'column' => $column],
        );
    }

    public function rewriting(Uuid $companyId, string $table, string $column, Uuid $rowId, string $value): void
    {
        // What a delete noted says what that delete did, not what stands now.
        $this->connection->executeStatement(
            \sprintf('UPDATE record_merge_move m SET to_value = CASE WHEN m.column_name = :column THEN :value ELSE m.to_value END, snapshot = CASE WHEN m.snapshot->>:column = t.%1$s::text THEN jsonb_set(m.snapshot, ARRAY[CAST(:column AS text)], to_jsonb(CAST(:value AS %2$s))) ELSE m.snapshot END FROM %3$s t, record_removal o WHERE t.id = :row AND t.company_id = :company AND m.company_id = :company AND m.table_name = :table AND m.row_id = t.id AND o.id = m.removal_id AND o.company_id = m.company_id AND o.kind = :merge AND ((m.column_name = :column AND m.to_value = t.%1$s::text) OR m.snapshot->>:column = t.%1$s::text)', $this->name($column), $this->columnType($table, $column), $this->name($table)),
            ['company' => $companyId->toRfc4122(), 'table' => $table, 'column' => $column, 'row' => $rowId->toRfc4122(), 'value' => $value, 'merge' => RemovalKind::Merge->value],
        );
    }

    public function noted(Uuid $companyId, Uuid $removalId, string $table, string $column): array
    {
        $noted = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT row_id::text AS row_id, from_value, to_value FROM record_merge_move WHERE removal_id = :removal AND company_id = :company AND table_name = :table AND column_name = :column ORDER BY row_id',
            ['company' => $companyId->toRfc4122(), 'removal' => $removalId->toRfc4122(), 'table' => $table, 'column' => $column],
        ) as $row) {
            $noted[self::text($row['row_id'])] = ['from' => null === $row['from_value'] ? null : self::text($row['from_value']), 'to' => self::text($row['to_value'])];
        }

        return $noted;
    }

    public function takenByOthers(Uuid $companyId, Uuid $undoneId, Uuid $keptId, string $table, string $link, string $column, string $value): array
    {
        return array_values(array_unique(\array_map(self::text(...), $this->connection->fetchFirstColumn(
            \sprintf("SELECT t.id::text FROM record_merge_move m JOIN record_removal o ON o.id = m.removal_id AND o.company_id = m.company_id JOIN %1\$s t ON t.id = m.row_id AND t.company_id = m.company_id JOIN record_merge_move l ON l.removal_id = m.removal_id AND l.company_id = m.company_id AND l.table_name = m.table_name AND l.row_id = m.row_id AND l.column_name = :link CROSS JOIN LATERAL jsonb_array_elements(o.items) WITH ORDINALITY AS i(item, place) WHERE m.company_id = :company AND m.table_name = :table AND m.column_name = :column AND m.from_value = :value AND t.%2\$s::text = m.to_value AND t.%3\$s = CAST(:kept AS uuid) AND i.item->>'id' = l.from_value AND o.id <> :undone AND o.kept_id = :kept AND o.kind = :merge AND o.state = :pending ORDER BY o.removed_at, o.id, i.place, t.id", $this->name($table), $this->name($column), $this->name($link)),
            ['company' => $companyId->toRfc4122(), 'undone' => $undoneId->toRfc4122(), 'kept' => $keptId->toRfc4122(), 'table' => $table, 'link' => $link, 'column' => $column, 'value' => $value, 'merge' => RemovalKind::Merge->value, 'pending' => RemovalState::Pending->value],
        ))));
    }

    public function removalsWithheld(Uuid $companyId, RecordSubject $subject): array
    {
        if (null === $subject->kindColumn || [] === $subject->withheldKinds) {
            return [];
        }

        return \array_map(self::text(...), $this->connection->fetchFirstColumn(
            'SELECT DISTINCT removal_id::text FROM record_removal_row WHERE company_id = :company AND table_name = :table AND cleared_column IS NULL AND snapshot->>:kind = ANY(CAST(:withheld AS text[]))',
            ['company' => $companyId->toRfc4122(), 'table' => $subject->table, 'kind' => $subject->kindColumn, 'withheld' => self::texts($subject->withheldKinds)],
        ));
    }

    public function forgetChanges(Uuid $companyId, Uuid $removalId): void
    {
        $this->connection->executeStatement('DELETE FROM record_merge_move WHERE removal_id = :removal AND company_id = :company', ['company' => $companyId->toRfc4122(), 'removal' => $removalId->toRfc4122()]);
    }

    public function tradedSince(Uuid $companyId, Uuid $keptId, array $transacting, \DateTimeImmutable $since): array
    {
        $traded = [];
        foreach ($transacting as $reference) {
            if (null === $reference->transactingAt) {
                continue;
            }
            [$naming, $parameters] = $this->naming($reference, $companyId, [$keptId]);
            if (null !== $reference->movesWhereColumn) {
                [$moving, $more] = $this->moving($reference);
                $parameters = [...$parameters, ...$more];
                $naming .= ' AND NOT ('.$moving.')';
            }
            $dated = \sprintf("%s >= date_trunc('second', CAST(:since AS timestamp))", $this->name($reference->transactingAt));
            if (null !== $reference->notTradingColumn) {
                // What the merge itself wrote under the record kept, such as the goods it carried, is no trade.
                $naming .= \sprintf(' AND %s::text <> ALL(CAST(:not_trading AS text[]))', $this->name($reference->notTradingColumn));
                $parameters['not_trading'] = self::texts($reference->notTradingValues);
            }
            if (null !== $reference->parentTable && null !== $reference->parentKey) {
                $dated = \sprintf('%s IN (SELECT p.id FROM %s p WHERE p.company_id = :company AND p.%s)', $this->name($reference->parentKey), $this->name($reference->parentTable), $dated);
            }
            // From the merge's second: a row dated within it, before or after, is taken as after, which only refuses more.
            $count = $this->connection->fetchOne(
                \sprintf('SELECT count(*)::int FROM %s WHERE %s AND %s', $this->name($reference->table), $naming, $dated),
                [...$parameters, 'since' => $since->format('Y-m-d H:i:s.u')],
            );
            if (!\is_int($count)) {
                throw new \LogicException('A count reads as an integer.');
            }
            if ($count > 0) {
                $traded[$reference->table] = ($traded[$reference->table] ?? 0) + $count;
            }
        }

        return self::byTable($traded);
    }

    public function merging(Uuid $companyId, array $ids, array $naming): array
    {
        $counts = [];
        foreach ($naming as $reference) {
            if (RecordUse::Ignored === $reference->onDelete) {
                continue;
            }
            [$condition, $parameters, $named] = $this->naming($reference, $companyId, $ids);
            $moves = match ($reference->onMerge) {
                RecordMerge::Moves, RecordMerge::MovesOrDrops => 'true',
                default => 'false',
            };
            if ('true' === $moves && null !== $reference->movesWhereColumn) {
                [$moves, $more] = $this->moving($reference);
                $parameters = [...$parameters, ...$more];
            }
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT %1$s AS id, (%2$s) AS moves, count(*)::int AS rows FROM %3$s WHERE %4$s GROUP BY 1, 2', $named, $moves, $this->name($reference->table), $condition),
                $parameters,
            );
            foreach ($rows as $row) {
                $count = \is_int($row['rows']) ? $row['rows'] : throw new \LogicException('A count reads as an integer.');
                $side = true === $row['moves'] ? 'moves' : 'stays';
                $id = self::text($row['id']);
                $counts[$id][$side][$reference->table] = ($counts[$id][$side][$reference->table] ?? 0) + $count;
            }
        }
        $merging = [];
        foreach ($ids as $id) {
            $merging[$id->toRfc4122()] = [
                'moves' => self::byTable($counts[$id->toRfc4122()]['moves'] ?? []),
                'stays' => self::byTable($counts[$id->toRfc4122()]['stays'] ?? []),
            ];
        }

        return $merging;
    }

    public function takeCopiesBack(Uuid $companyId, Uuid $mergeId, string $subject, Uuid $keptId, array $naming): void
    {
        $scope = ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122()];
        foreach ($this->connection->fetchAllAssociative('SELECT DISTINCT table_name, column_name FROM record_merge_move WHERE removal_id = :merge AND company_id = :company ORDER BY 1, 2', $scope) as $moved) {
            $table = self::text($moved['table_name']);
            $column = self::text($moved['column_name']);
            $parameters = [...$scope, 'table' => $table, 'column' => $column];
            $noted = 'm.removal_id = CAST(:merge AS uuid) AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column';
            // A copy still holding what the merge wrote: one changed between the merge and its delete stays as it was set.
            $copied = "r.company_id = :company AND r.table_name = :table AND r.snapshot->>'id' = m.row_id::text AND r.snapshot->>:column = m.to_value AND (m.snapshot IS NULL OR NOT ".self::changed('m.snapshot', 'r.snapshot').')';
            $binned = "r.cleared_column IS NULL AND $copied";
            $links = array_values(array_filter($naming, static fn (RecordReference $reference): bool => $reference->table === $table && $reference->column === $column));
            if ([] === $links) {
                $this->connection->executeStatement(\sprintf('UPDATE record_merge_move m SET removal_id = r.removal_id FROM record_removal_row r WHERE %s AND %s', $noted, $binned), $parameters);
                continue;
            }
            // The document of a line copied with it is another version too, as one whose lines move back is.
            foreach ($links as $reference) {
                if (null !== $reference->parentTable && null !== $reference->parentKey && $this->isVersioned($reference->parentTable)) {
                    foreach (self::COPIES as $copies => $ofARow) {
                        $this->connection->executeStatement(
                            \sprintf("UPDATE %1\$s p SET snapshot = %2\$s WHERE p.company_id = :company AND p.table_name = :parent AND p.%3\$s AND p.snapshot->>'id' IN (SELECT r.snapshot->>:key FROM %1\$s r JOIN record_merge_move m ON %4\$s WHERE r.%3\$s AND %5\$s)", $copies, self::copyAsAnotherVersion('p.snapshot'), $ofARow, $noted, $copied),
                            [...$parameters, 'parent' => $reference->parentTable, 'key' => $reference->parentKey],
                        );
                    }
                }
            }
            $value = \sprintf("COALESCE(to_jsonb(CAST(m.from_value AS %s)), 'null'::jsonb)", $this->columnType($table, $column));
            $snapshot = \sprintf('jsonb_set(r.snapshot, ARRAY[CAST(:column AS text)], %s)', $value);
            $snapshot = $this->isVersioned($table) ? self::copyAsAnotherVersion($snapshot) : $snapshot;
            // An erasure copies the drafts as the merge left them; undone, it writes those copies as they stand.
            $this->connection->executeStatement(\sprintf('UPDATE %s r SET snapshot = %s FROM record_merge_move m WHERE %s AND r.%s AND %s', self::ERASED, $snapshot, $noted, self::COPIES[self::ERASED], $copied), $parameters);
            $this->connection->executeStatement(
                \sprintf("UPDATE record_removal_row r SET snapshot = %s, removal_id = CASE WHEN r.step > %d AND EXISTS (SELECT 1 FROM record_removal_row k WHERE k.removal_id = r.removal_id AND k.company_id = r.company_id AND k.table_name = :subject AND k.step = %d AND k.snapshot->>'id' = :kept) THEN CAST(:merge AS uuid) ELSE r.removal_id END FROM record_merge_move m WHERE %s AND %s", $snapshot, self::RECORD_STEP, self::RECORD_STEP, $noted, $binned),
                [...$parameters, 'subject' => $subject, 'kept' => $keptId->toRfc4122()],
            );
            $this->connection->executeStatement(
                \sprintf("UPDATE record_removal_row r SET snapshot = jsonb_set(r.snapshot, '{value}', %s), removal_id = CAST(:merge AS uuid) FROM record_merge_move m WHERE %s AND r.company_id = :company AND r.table_name = :table AND r.cleared_column = :column AND r.snapshot->>'id' = m.row_id::text AND r.snapshot->>'value' = m.to_value", $value, $noted),
                $parameters,
            );
        }
    }

    public function namedBy(Uuid $companyId, Uuid $takenBy, RecordReference $reference): array
    {
        $named = [];
        $id = RecordLink::CompanyPath === $reference->link ? "split_part(r.snapshot->>:column, '/', 2)" : 'r.snapshot->>:column';
        foreach (self::COPIES as $copies => $ofARow) {
            [$moving, $parameters] = $this->copiesMoving($companyId, $takenBy, $reference, $copies);
            $named = [...$named, ...\array_map(self::text(...), $this->connection->fetchFirstColumn(
                \sprintf('SELECT DISTINCT %s FROM %s r WHERE %s AND r.snapshot->>:column IS NOT NULL ORDER BY 1', $id, $copies, $moving),
                $parameters,
            ))];
        }

        return \array_map(Uuid::fromString(...), $named);
    }

    public function mergedInto(Uuid $companyId, RecordSubject $subject, Uuid $id): ?FollowedMerge
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'id' => $id->toRfc4122()];
        $aliased = MergedAway::Aliased === $subject->mergedAway;
        $standing = $this->connection->fetchAssociative(
            \sprintf('SELECT %s AS into_id FROM %s WHERE company_id = :company AND id = :id FOR SHARE', $aliased ? 'merged_into_id::text' : 'CAST(NULL AS text)', $this->name($subject->table)),
            $parameters,
        );
        if (false !== $standing && null === $standing['into_id']) {
            return null;
        }
        if (!$aliased) {
            // One a merge removed has no row to say so: the merge that took it does, until it is undone.
            $merge = $this->connection->fetchAssociative(
                "SELECT id::text AS id, kept_id::text AS kept, state FROM record_removal WHERE company_id = :company AND subject = :subject AND kind = :merge AND state <> :restored AND kept_id IS NOT NULL AND items @> jsonb_build_array(jsonb_build_object('id', CAST(:id AS text))) ORDER BY removed_at DESC, id DESC LIMIT 1",
                [...$parameters, 'subject' => $subject->table, 'merge' => RemovalKind::Merge->value, 'restored' => RemovalState::Restored->value],
            );

            return false === $merge ? null : new FollowedMerge(Uuid::fromString(self::text($merge['kept'])), RemovalState::Pending->value === $merge['state'] ? Uuid::fromString(self::text($merge['id'])) : null);
        }
        if (false === $standing) {
            return null;
        }
        // The alias names the last record kept: the merges still undoable say, between them, by which one it went first.
        $links = $this->connection->fetchAllAssociative(
            "SELECT removal_id::text AS merge, from_value, to_value FROM record_merge_move WHERE company_id = :company AND table_name = :subject AND column_name = 'merged_into_id' AND row_id = :id",
            [...$parameters, 'subject' => $subject->table],
        );
        foreach ($links as $link) {
            if (null === $link['from_value']) {
                return new FollowedMerge(Uuid::fromString(self::text($link['to_value'])), Uuid::fromString(self::text($link['merge'])));
            }
        }
        // Its own merge is final: it stands where that one left it, before those that moved it on.
        $after = array_column($links, 'to_value');
        foreach ($links as $link) {
            if (!\in_array($link['from_value'], $after, true)) {
                return new FollowedMerge(Uuid::fromString(self::text($link['from_value'])), null);
            }
        }

        return new FollowedMerge(Uuid::fromString(self::text($standing['into_id'])), null);
    }

    public function follow(Uuid $companyId, Uuid $takenBy, RecordReference $reference, Uuid $id, FollowedMerge $merge): int
    {
        $moved = 0;
        $column = $this->name($reference->column);
        $kept = $this->value($reference, $companyId, $merge->keptId);
        foreach (self::COPIES as $copies => $ofARow) {
            [$moving, $parameters] = $this->copiesMoving($companyId, $takenBy, $reference, $copies);
            $parameters = [...$parameters, 'from' => $this->value($reference, $companyId, $id), 'kept' => $kept];
            $moving .= ' AND r.snapshot->>:column = :from';
            if ([] !== $reference->twinColumns) {
                $twins = static fn (string $other): string => self::twins($reference, $other);
                // A row the undo under way takes back stands beside what is put back as it will then be, not as it is.
                $standing = "(to_jsonb(k) || COALESCE((SELECT jsonb_object_agg(m.column_name, to_jsonb(m.from_value)) FROM record_merge_move m WHERE m.removal_id = :by AND m.company_id = k.company_id AND m.table_name = :table AND m.row_id = k.id AND to_jsonb(k)->>m.column_name = m.to_value), '{}'::jsonb))";
                $gone = \sprintf('DELETE FROM %1$s r WHERE %2$s AND (EXISTS (SELECT 1 FROM %1$s o WHERE o.company_id = r.company_id AND o.%3$s = :by AND o.table_name = :table AND o.%4$s AND o.snapshot->>:column = :kept AND %5$s) OR EXISTS (SELECT 1 FROM %6$s k WHERE k.company_id = :company AND k.%7$s::text = :kept AND %8$s))', $copies, $moving, self::TAKEN_BY[$copies], $ofARow, $twins('o.snapshot'), $this->name($reference->table), $column, $twins($standing));
                $this->connection->executeStatement(
                    null === $merge->mergeId ? $gone : \sprintf('WITH gone AS (%s RETURNING r.snapshot) INSERT INTO record_removal_row (id, removal_id, company_id, table_name, step, snapshot) SELECT gen_random_uuid(), :merge, :company, :table, %d, snapshot FROM gone', $gone, self::OWNED_STEP),
                    null === $merge->mergeId ? $parameters : [...$parameters, 'merge' => $merge->mergeId->toRfc4122()],
                );
            }
            // The document of a line that moves is another version of it, as one whose lines a merge moves is.
            if (null !== $reference->parentTable && null !== $reference->parentKey && $this->isVersioned($reference->parentTable)) {
                $this->connection->executeStatement(
                    \sprintf("UPDATE %1\$s p SET snapshot = %2\$s WHERE p.company_id = :company AND p.%3\$s = :by AND p.table_name = :parent AND p.%4\$s AND p.snapshot->>'id' IN (SELECT r.snapshot->>:key FROM %1\$s r WHERE %5\$s)", $copies, self::copyAsAnotherVersion('p.snapshot'), self::TAKEN_BY[$copies], $ofARow, $moving),
                    [...array_diff_key($parameters, ['kept' => true]), 'parent' => $reference->parentTable, 'key' => $reference->parentKey],
                );
            }
            $snapshot = \sprintf('jsonb_set(r.snapshot, ARRAY[CAST(:column AS text)], to_jsonb(CAST(:kept AS %s)))', $this->columnType($reference->table, $reference->column));
            $noted = null === $merge->mergeId ? '' : \sprintf(", noted AS (INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value, snapshot) SELECT gen_random_uuid(), :merge, :company, :table, :column, CAST(snapshot->>'id' AS uuid), :from, :kept, %s FROM moved)", RecordMerge::MovesOrDrops === $reference->onMerge ? 'snapshot' : 'CAST(NULL AS jsonb)');
            $count = $this->connection->fetchOne(
                \sprintf('WITH moved AS (UPDATE %s r SET snapshot = %s WHERE %s RETURNING r.snapshot)%s SELECT count(DISTINCT snapshot->>:owner)::int FROM moved', $copies, $this->isVersioned($reference->table) ? self::copyAsAnotherVersion($snapshot) : $snapshot, $moving, $noted),
                [...$parameters, 'owner' => $reference->parentKey ?? 'id', ...(null === $merge->mergeId ? [] : ['merge' => $merge->mergeId->toRfc4122()])],
            );
            $moved += \is_int($count) ? $count : throw new \LogicException('A count reads as an integer.');
        }

        return $moved;
    }

    public function parting(Uuid $companyId, Uuid $undoneId, RecordReference $reference): array
    {
        // The undo takes a row back to its own record, or gives its other one back to it: either parts it from its twins.
        $parted = [$reference->column, ...$reference->twinColumns];
        $kept = RecordLink::CompanyPath === $reference->link ? "r.company_id::text || '/' || o.kept_id::text" : 'o.kept_id::text';
        $rank = null === $reference->rankColumn ? 'CAST(NULL AS text)' : \sprintf('k.%s::text', $this->name($reference->rankColumn));
        // The other merge is held, so that its own undo running meanwhile is waited for; the first made, first put back.
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT r.id::text AS copy, o.id::text AS merge, o.kept_id::text AS kept, twin.rank FROM record_removal_row r JOIN record_removal o ON o.id = r.removal_id AND o.company_id = r.company_id CROSS JOIN LATERAL (SELECT %5$s AS rank FROM record_merge_move m JOIN %2$s k ON k.id = m.row_id AND k.company_id = m.company_id WHERE m.removal_id = :undone AND m.company_id = :company AND m.table_name = :table AND m.column_name = ANY(CAST(:parted AS text[])) AND to_jsonb(k)->>m.column_name = m.to_value AND k.%3$s::text = %6$s AND %4$s LIMIT 1) AS twin WHERE r.company_id = :company AND r.removal_id <> :undone AND r.table_name = :table AND r.step = %1$d AND r.cleared_column IS NULL AND o.subject = :subject AND o.kind = :merge AND o.state = :pending ORDER BY o.removed_at, o.id, r.id FOR SHARE OF o', self::OWNED_STEP, $this->name($reference->table), $this->name($reference->column), self::twins($reference, 'to_jsonb(k)'), $rank, $kept),
            ['company' => $companyId->toRfc4122(), 'undone' => $undoneId->toRfc4122(), 'table' => $reference->table, 'subject' => (string) $reference->subject, 'merge' => RemovalKind::Merge->value, 'pending' => RemovalState::Pending->value, 'parted' => self::texts($parted)],
        );

        return \array_map(static fn (array $row): PartedTwin => new PartedTwin($reference, Uuid::fromString(self::text($row['copy'])), Uuid::fromString(self::text($row['merge'])), Uuid::fromString(self::text($row['kept'])), null === $row['rank'] ? null : self::text($row['rank'])), $rows);
    }

    public function standApart(Uuid $companyId, PartedTwin $parted): void
    {
        $reference = $parted->reference;
        $kept = $this->value($reference, $companyId, $parted->keptId);
        $parameters = ['company' => $companyId->toRfc4122(), 'copy' => $parted->copyId->toRfc4122(), 'column' => $reference->column, 'kept' => $kept];
        $snapshot = 'jsonb_set(r.snapshot, ARRAY[CAST(:column AS text)], to_jsonb(CAST(:kept AS text)))';
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT r.snapshot->>\'id\' AS id, r.snapshot->>:column AS from_value, (%1$s)::text AS stands FROM record_removal_row r WHERE r.id = :copy AND r.company_id = :company AND NOT EXISTS (SELECT 1 FROM %2$s k WHERE k.company_id = :company AND k.%3$s::text = :kept AND %4$s)', $this->isVersioned($reference->table) ? self::copyAsAnotherVersion($snapshot) : $snapshot, $this->name($reference->table), $this->name($reference->column), self::twins($reference, 'to_jsonb(k)')),
            $parameters,
        );
        if (false === $row) {
            return;
        }
        $stands = self::text($row['stands']);
        $this->write($reference->table, $stands);
        $this->connection->executeStatement(
            "INSERT INTO record_merge_move (id, removal_id, company_id, table_name, column_name, row_id, from_value, to_value, snapshot) SELECT gen_random_uuid(), :merge, :company, :table, :column, CAST(CAST(:stands AS jsonb)->>'id' AS uuid), :from, :kept, CAST(:stands AS jsonb)",
            ['merge' => $parted->mergeId->toRfc4122(), 'company' => $companyId->toRfc4122(), 'table' => $reference->table, 'column' => $reference->column, 'stands' => $stands, 'from' => $row['from_value'], 'kept' => $kept],
        );
        $this->connection->executeStatement('DELETE FROM record_removal_row WHERE id = :copy AND company_id = :company', ['copy' => $parted->copyId->toRfc4122(), 'company' => $companyId->toRfc4122()]);
        if (null !== $parted->rank && null !== $reference->rankColumn) {
            // It stands where its twin did; its own rank, noted, goes back with it.
            $id = Uuid::fromString(self::text($row['id']));
            $this->rewriting($companyId, $reference->table, $reference->rankColumn, $id, $parted->rank);
            $this->set($companyId, $parted->mergeId, $reference->table, $reference->rankColumn, [$id], $parted->rank);
        }
    }

    /**
     * Once a merge, or its undo, has moved rows that another merge moved too, by another column: what that one remembers of
     * them follows, or its own undo would give back one a person took away since naming a record merged into another.
     */
    private function rememberedElsewhere(Uuid $companyId, Uuid $mergeId, string $table, string $column, bool $undone): void
    {
        [$was, $is] = $undone ? ['to_value', 'from_value'] : ['from_value', 'to_value'];
        $this->connection->executeStatement(
            \sprintf('UPDATE record_merge_move o SET snapshot = jsonb_set(o.snapshot, ARRAY[CAST(:column AS text)], to_jsonb(CAST(m.%1$s AS %2$s))) FROM record_merge_move m WHERE m.removal_id = :merge AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column AND m.%1$s IS NOT NULL AND o.company_id = m.company_id AND o.table_name = m.table_name AND o.row_id = m.row_id AND o.removal_id <> m.removal_id AND o.column_name <> m.column_name AND o.snapshot->>:column = m.%3$s', $is, $this->columnType($table, $column), $was),
            ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122(), 'table' => $table, 'column' => $column],
        );
    }

    /** Whether a row, given as jsonb, says of its other record what the copy `r` does. */
    private static function twins(RecordReference $reference, string $row): string
    {
        return implode(' AND ', \array_map(static fn (string $twin): string => \sprintf("%1\$s->'%2\$s' IS NOT DISTINCT FROM r.snapshot->'%2\$s'", $row, $twin), $reference->twinColumns));
    }

    /**
     * The copies of a reference's rows one delete or erasure took, on those a merge would move: a draft, not an issued
     * document, a line as its document copied beside it is.
     *
     * @return array{string, array<string, string>}
     */
    private function copiesMoving(Uuid $companyId, Uuid $takenBy, RecordReference $reference, string $copies): array
    {
        $by = self::TAKEN_BY[$copies];
        $ofARow = self::COPIES[$copies];
        $condition = \sprintf('r.company_id = :company AND r.%s = :by AND r.table_name = :table AND r.%s', $by, $ofARow);
        $parameters = ['company' => $companyId->toRfc4122(), 'by' => $takenBy->toRfc4122(), 'table' => $reference->table, 'column' => $reference->column];
        if (null !== $reference->whereColumn && null !== $reference->whereValue) {
            $condition .= ' AND r.snapshot->>:where_column = :scope';
            $parameters = [...$parameters, 'where_column' => $reference->whereColumn, 'scope' => $reference->whereValue];
        }
        if (null === $reference->movesWhereColumn) {
            return [$condition, $parameters];
        }
        $of = null === $reference->parentTable ? 'r' : 'd';
        $moves = \sprintf('%s.snapshot->>:moves_column = ANY(CAST(:moving AS text[]))', $of);
        $parameters = [...$parameters, 'moves_column' => $reference->movesWhereColumn, 'moving' => self::texts($reference->movesWhereValues)];
        if (null !== $reference->movesAlsoWhereColumn) {
            $moves .= \sprintf(' AND %s.snapshot->>:also_column = ANY(CAST(:moving_also AS text[]))', $of);
            $parameters = [...$parameters, 'also_column' => $reference->movesAlsoWhereColumn, 'moving_also' => self::texts($reference->movesAlsoWhereValues)];
        }
        if (null !== $reference->parentTable) {
            $moves = \sprintf("EXISTS (SELECT 1 FROM %s d WHERE d.company_id = r.company_id AND d.%s = :by AND d.table_name = :document AND d.%s AND d.snapshot->>'id' = r.snapshot->>:document_key AND %s)", $copies, $by, $ofARow, $moves);
            $parameters = [...$parameters, 'document' => $reference->parentTable, 'document_key' => (string) $reference->parentKey];
        }

        return [$condition.' AND '.$moves, $parameters];
    }

    /** The copy with its version one further; one copied before its table kept versions is left to the column's default. */
    private static function copyAsAnotherVersion(string $snapshot): string
    {
        return \sprintf('CASE WHEN (%1$s)->>\'version\' IS NULL THEN %1$s ELSE jsonb_set(%1$s, \'{version}\', to_jsonb(CAST((%1$s)->>\'version\' AS int) + 1)) END', $snapshot);
    }

    /** Whether a row holds another value than when it was copied, what the merge itself writes of it aside. */
    private static function changed(string $copied, string $now): string
    {
        return \sprintf("EXISTS (SELECT 1 FROM jsonb_each(%1\$s) AS was(name, held) WHERE was.name <> ALL(ARRAY[CAST(:column AS text), 'version', 'updated_at']) AND (%2\$s)->was.name IS NOT NULL AND (%2\$s)->was.name <> was.held)", $copied, $now);
    }

    /**
     * Gives the record merged away its own value again where the one the merge moved was changed since, or taken off the
     * record kept, which keeps its own under a new id: the row the merge moved keeps its id, which an earlier merge may
     * have noted too. A row that only uses the record and was taken away since stays away, and one whose other record is
     * gone has nothing to go back to.
     *
     * @return int how many values the record kept keeps as they were changed
     */
    private function leaveChanged(Uuid $companyId, Uuid $mergeId, string $table, string $column, bool $owned): int
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122(), 'table' => $table, 'column' => $column];
        $noted = 'm.removal_id = CAST(:merge AS uuid) AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column AND m.snapshot IS NOT NULL';
        // A copy in the bin still naming the record kept is one changed since: every other was taken back.
        $renamed = \array_map(self::text(...), $this->connection->fetchFirstColumn(
            \sprintf("UPDATE record_removal_row r SET snapshot = jsonb_set(r.snapshot, '{id}', to_jsonb(gen_random_uuid())) FROM record_merge_move m WHERE %s AND r.company_id = :company AND r.table_name = :table AND r.cleared_column IS NULL AND r.snapshot->>'id' = m.row_id::text AND r.snapshot->>:column = m.to_value RETURNING m.row_id::text", $noted),
            $parameters,
        ));
        $back = \sprintf('jsonb_set(m.snapshot, ARRAY[CAST(:column AS text)], to_jsonb(CAST(m.from_value AS %s)))', $this->columnType($table, $column));
        $rows = $this->connection->fetchAllAssociative(
            \sprintf("SELECT m.row_id::text AS id, (%1\$s)::text AS back, CASE WHEN t.id IS NOT NULL THEN jsonb_set(to_jsonb(t), '{id}', to_jsonb(gen_random_uuid()))::text END AS stays FROM record_merge_move m LEFT JOIN %2\$s t ON t.id = m.row_id AND t.company_id = :company WHERE %3\$s AND CASE WHEN t.id IS NOT NULL THEN t.%4\$s::text = m.to_value AND %5\$s ELSE (CAST(:owned AS boolean) OR m.row_id::text = ANY(CAST(:renamed AS text[]))) AND NOT EXISTS (SELECT 1 FROM record_removal_row r WHERE r.company_id = :company AND r.table_name = :table AND r.cleared_column IS NULL AND r.snapshot->>'id' = m.row_id::text) END ORDER BY m.row_id", $this->isVersioned($table) ? self::copyAsAnotherVersion($back) : $back, $this->name($table), $noted, $this->name($column), self::changed('m.snapshot', 'to_jsonb(t)')),
            [...$parameters, 'owned' => $owned ? 'true' : 'false', 'renamed' => self::texts($renamed)],
        );
        $kept = 0;
        foreach ($rows as $row) {
            $this->connection->beginTransaction();
            try {
                if (null !== $row['stays']) {
                    $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE id = :id AND company_id = :company', $this->name($table)), ['id' => self::text($row['id']), 'company' => $companyId->toRfc4122()]);
                    $this->write($table, self::text($row['stays']));
                }
                $this->write($table, self::text($row['back']));
                $this->connection->commit();
                ++$kept;
            } catch (ConstraintViolationException) {
                $this->connection->rollBack();
            }
        }

        return $kept;
    }

    /** Writes one row from its copy, with the columns the copy holds that the table still has. */
    private function write(string $table, string $copy): void
    {
        $columns = \array_map(fn (mixed $column): string => $this->name(self::text($column)), $this->connection->fetchFirstColumn(
            "SELECT c.column_name FROM information_schema.columns c WHERE c.table_schema = current_schema() AND c.table_name = :table AND c.is_generated = 'NEVER' AND c.column_name IN (SELECT jsonb_object_keys(CAST(:copy AS jsonb))) ORDER BY c.ordinal_position",
            ['table' => $table, 'copy' => $copy],
        ));
        $this->connection->executeStatement(
            \sprintf('INSERT INTO %1$s (%2$s) SELECT %3$s FROM jsonb_populate_record(NULL::%1$s, CAST(:copy AS jsonb)) AS r', $this->name($table), implode(', ', $columns), implode(', ', \array_map(static fn (string $column): string => 'r.'.$column, $columns))),
            ['copy' => $copy],
        );
    }

    public function moveBack(Uuid $companyId, Uuid $mergeId, array $naming): array
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122()];
        $table = null;
        $kept = [];
        $this->connection->beginTransaction();
        try {
            $links = $noted = [];
            foreach ($this->connection->fetchAllAssociative('SELECT DISTINCT table_name, column_name FROM record_merge_move WHERE removal_id = :merge AND company_id = :company ORDER BY 1, 2', $parameters) as $moved) {
                $table = self::text($moved['table_name']);
                $column = self::text($moved['column_name']);
                $references = array_values(array_filter($naming, static fn (RecordReference $reference): bool => $reference->table === $table && $reference->column === $column));
                if ([] === $references) {
                    $noted[] = [$table, $column, $references];
                } else {
                    $links[] = [$table, $column, $references];
                }
            }
            // The links first: what else the merge changed of a row, a main photo's role, holds only among the rows of its own record.
            foreach ([...$links, ...$noted] as [$table, $column, $references]) {
                foreach ($references as $reference) {
                    $this->documentsChanged($companyId, $mergeId, $table, $column, $reference, null);
                }
                if ([] !== $references) {
                    $changed = $this->leaveChanged($companyId, $mergeId, $table, $column, [] !== array_filter($references, static fn (RecordReference $reference): bool => RecordUse::Owned === $reference->onDelete));
                    if ($changed > 0) {
                        $kept[$table] = ($kept[$table] ?? 0) + $changed;
                    }
                }
                // Only a row that still names the record kept: one someone filed elsewhere since stays as they set it.
                $this->connection->executeStatement(
                    \sprintf('UPDATE %1$s AS t SET %2$s = CAST(m.from_value AS %3$s)%4$s FROM record_merge_move m WHERE m.removal_id = :merge AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column AND t.id = m.row_id AND t.company_id = :company AND t.%2$s::text = m.to_value', $this->name($table), $this->name($column), $this->columnType($table, $column), $this->versioned($table, 't.')),
                    [...$parameters, 'table' => $table, 'column' => $column],
                );
                if (array_any($references, static fn (RecordReference $reference): bool => RecordMerge::MovesOrDrops === $reference->onMerge)) {
                    $this->rememberedElsewhere($companyId, $mergeId, $table, $column, true);
                }
            }
            $this->connection->executeStatement('DELETE FROM record_merge_move WHERE removal_id = :merge AND company_id = :company', $parameters);
            $this->connection->commit();

            return self::byTable($kept);
        } catch (UniqueConstraintViolationException|ForeignKeyConstraintViolationException|NotNullConstraintViolationException $inTheWay) {
            $this->connection->rollBack();
            throw new RemovalConflict($table ?? 'record_merge_move', $inTheWay);
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }
    }

    public function forget(Uuid $companyId, Uuid $removalId): array
    {
        $parameters = ['company' => $companyId->toRfc4122(), 'removal' => $removalId->toRfc4122()];
        $named = [];
        // A link the delete emptied names no file: its copy holds a row's id and the record's.
        foreach ($this->connection->fetchFirstColumn('SELECT DISTINCT table_name FROM record_removal_row WHERE removal_id = :removal AND company_id = :company AND cleared_column IS NULL', $parameters) as $table) {
            foreach ($this->unnamedFiles->columnsOf(self::text($table)) as $column) {
                foreach ($this->connection->fetchFirstColumn(
                    'SELECT DISTINCT snapshot->>:column FROM record_removal_row WHERE removal_id = :removal AND company_id = :company AND table_name = :table AND snapshot->>:column IS NOT NULL',
                    [...$parameters, 'table' => $table, 'column' => $column],
                ) as $id) {
                    $named[] = self::text($id);
                }
            }
        }
        $this->connection->executeStatement('DELETE FROM record_removal_row WHERE removal_id = :removal AND company_id = :company', $parameters);
        $this->connection->executeStatement('DELETE FROM record_merge_move WHERE removal_id = :removal AND company_id = :company', $parameters);

        return $this->unnamedFiles->among($companyId, $named);
    }

    /**
     * The references a merge moves for some of a document's states only and those that say so (`heldFirst`), each with the
     * document's table, in one order for every merge and undo: these are the rows a document's own act, or a record's own
     * save, holds first.
     *
     * @param list<RecordReference> $naming
     *
     * @return list<array{string, RecordReference}>
     */
    private static function byDocument(array $naming): array
    {
        $documents = [];
        foreach ($naming as $reference) {
            if (null !== $reference->movesWhereColumn || $reference->heldFirst) {
                $documents[] = [$reference->parentTable ?? $reference->table, $reference];
            }
        }
        usort($documents, static fn (array $a, array $b): int => [$a[0], $a[1]->table, $a[1]->column] <=> [$b[0], $b[1]->table, $b[1]->column]);

        return $documents;
    }

    /**
     * A record held only while its link moves may still be named meanwhile (FOR NO KEY UPDATE): a receipt names its products
     * line after line in its own order, and would be waited for on one while it waits for another. Its own save still waits.
     *
     * @param array<string, string> $parameters what the condition on the naming rows is matched on
     */
    private function lockDocuments(Uuid $companyId, string $document, RecordReference $reference, string $condition, array $parameters): void
    {
        $named = \sprintf('SELECT held.id FROM %1$s AS held WHERE held.company_id = :company AND held.id IN (SELECT %2$s FROM %3$s WHERE %4$s)', $this->name($document), null === $reference->parentTable ? 'id' : $this->name((string) $reference->parentKey), $this->name($reference->table), $condition);
        $this->connection->executeQuery(
            $named.($reference->heldFirst ? ' ORDER BY held.id FOR NO KEY UPDATE OF held' : ' ORDER BY held.id FOR UPDATE OF held'),
            [...$parameters, 'company' => $companyId->toRfc4122()],
        );
    }

    /**
     * Where a reference's column names some of the records, its scope said, and the record each row names as text. A
     * company path is matched whole, so the column's own index serves.
     *
     * @param list<Uuid> $ids
     *
     * @return array{string, array<string, string>, string} the condition, its parameters and the id each row names
     */
    private function naming(RecordReference $reference, Uuid $companyId, array $ids): array
    {
        $column = $this->name($reference->column);
        [$cast, $named] = match ($reference->link) {
            RecordLink::Id => ['uuid', $column.'::text'],
            RecordLink::CompanyPath => ['text', \sprintf("split_part(%s, '/', 2)", $column)],
            RecordLink::IdList => self::unread($reference),
        };
        $values = '{'.implode(',', \array_map(fn (Uuid $id): string => $this->value($reference, $companyId, $id), $ids)).'}';
        $condition = \sprintf('company_id = :company AND %s = ANY(CAST(:ids AS %s[]))', $column, $cast);
        if (null !== $reference->belowTable && null !== $reference->belowColumn) {
            // The row names one belonging to the record, which names the record.
            $below = $this->name($reference->belowTable);
            $owner = $this->name($reference->belowColumn);
            $condition = \sprintf('company_id = :company AND %1$s IN (SELECT o.id FROM %2$s o WHERE o.company_id = :company AND o.%3$s = ANY(CAST(:ids AS %4$s[])))', $column, $below, $owner, $cast);
            $named = \sprintf('(SELECT o.%3$s FROM %2$s o WHERE o.id = %1$s)::text', $column, $below, $owner);
        }
        $parameters = ['company' => $companyId->toRfc4122(), 'ids' => $values];
        if (null !== $reference->aliases) {
            $condition .= $reference->aliases ? ' AND merged_into_id IS NOT NULL' : ' AND merged_into_id IS NULL';
        }
        if (null !== $reference->whereColumn && null !== $reference->whereValue) {
            $condition .= \sprintf(' AND %s = :scope', $this->name($reference->whereColumn));
            $parameters['scope'] = $reference->whereValue;
        }

        return [$condition, $parameters, $named];
    }

    /**
     * The condition only a subject's records meet, when only some of its rows are (a draft) or some are of a kind withheld
     * from the person asking, and its parameters.
     *
     * @return array{string, array<string, string>}
     */
    private function scope(RecordSubject $subject, string $alias): array
    {
        $condition = '';
        $parameters = [];
        if (null !== $subject->whereColumn) {
            $condition .= \sprintf(' AND %s%s::text = ANY(CAST(:records_where AS text[]))', $alias, $this->name($subject->whereColumn));
            $parameters['records_where'] = self::texts($subject->whereValues);
        }
        if (null !== $subject->kindColumn && [] !== $subject->withheldKinds) {
            $condition .= \sprintf(' AND %s%s::text <> ALL(CAST(:records_withheld AS text[]))', $alias, $this->name($subject->kindColumn));
            $parameters['records_withheld'] = self::texts($subject->withheldKinds);
        }

        return [$condition, $parameters];
    }

    /** The column's own type, as the database writes it, which a value written into it is cast to. */
    private function columnType(string $table, string $column): string
    {
        $type = $this->connection->fetchOne(
            'SELECT format_type(a.atttypid, a.atttypmod) FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = :table AND a.attname = :column AND NOT a.attisdropped',
            ['table' => $table, 'column' => $column],
        );

        return \is_string($type) ? $type : throw new \LogicException(\sprintf('%s.%s has no type: it is gone.', $table, $column));
    }

    /**
     * A row a merge points elsewhere is another version of it, so an editor that had it open saves over it only knowingly;
     * a table that keeps no version is left as it is.
     */
    private function versioned(string $table, string $alias): string
    {
        return $this->isVersioned($table) ? \sprintf(', version = %sversion + 1', $alias) : '';
    }

    private function isVersioned(string $table): bool
    {
        return true === $this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table AND column_name = 'version')",
            ['table' => $table],
        );
    }

    /**
     * A document whose lines a merge pointed elsewhere, or back, is another version of it, so an editor that had it open
     * saves over it only knowingly.
     */
    private function documentsChanged(Uuid $companyId, Uuid $mergeId, string $table, string $column, RecordReference $reference, ?string $from): void
    {
        if (null === $reference->parentTable || null === $reference->parentKey || '' === $this->versioned($reference->parentTable, '')) {
            return;
        }
        $this->connection->executeStatement(
            \sprintf('UPDATE %1$s AS p SET version = p.version + 1 WHERE p.company_id = :company AND p.id IN (SELECT t.%3$s FROM %2$s t JOIN record_merge_move m ON m.row_id = t.id WHERE m.removal_id = :merge AND m.company_id = :company AND m.table_name = :table AND m.column_name = :column AND (CAST(:from AS text) IS NULL OR m.from_value = :from))', $this->name($reference->parentTable), $this->name($table), $this->name($reference->parentKey)),
            ['company' => $companyId->toRfc4122(), 'merge' => $mergeId->toRfc4122(), 'table' => $table, 'column' => $column, 'from' => $from],
        );
    }

    private function name(string $identifier): string
    {
        return $this->connection->quoteSingleIdentifier($identifier);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A name, an id or a label reads as text.');
    }

    /**
     * The condition a row a merge moves meets, when its reference moves only some, and the values it is matched on.
     *
     * @return array{string, array<string, string>}
     */
    private function moving(RecordReference $reference): array
    {
        if (null === $reference->movesWhereColumn) {
            throw new \LogicException(\sprintf('%s.%s moves every row naming the record.', $reference->table, $reference->column));
        }

        // The columns are the document's when the row belongs to one: the row moves when the document meets them.
        $through = null !== $reference->parentTable && null !== $reference->parentKey;
        $prefix = $through ? 'p.' : '';
        $condition = \sprintf('%s%s::text = ANY(CAST(:moving AS text[]))', $prefix, $this->name($reference->movesWhereColumn));
        $parameters = ['moving' => self::texts($reference->movesWhereValues)];
        if (null !== $reference->movesAlsoWhereColumn) {
            $condition .= \sprintf(' AND %s%s::text = ANY(CAST(:moving_also AS text[]))', $prefix, $this->name($reference->movesAlsoWhereColumn));
            $parameters['moving_also'] = self::texts($reference->movesAlsoWhereValues);
        }
        if ($through) {
            $condition = \sprintf('%s IN (SELECT p.id FROM %s p WHERE p.company_id = :company AND %s)', $this->name((string) $reference->parentKey), $this->name((string) $reference->parentTable), $condition);
        }

        return [$condition, $parameters];
    }

    /**
     * @param array<string, int> $counts by table
     *
     * @return list<array{table: string, count: int}> in the tables' order
     */
    private static function byTable(array $counts): array
    {
        ksort($counts);

        return \array_map(static fn (string $table, int $count): array => ['table' => $table, 'count' => $count], array_keys($counts), array_values($counts));
    }

    /**
     * A PostgreSQL text array of the values, each quoted.
     *
     * @param list<string> $values
     */
    private static function texts(array $values): string
    {
        return '{'.implode(',', \array_map(static fn (string $value): string => '"'.addcslashes($value, '"\\').'"', $values)).'}';
    }

    /** @param list<Uuid> $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)).'}';
    }

    /**
     * What a row of the reference holds when it names the record: its id, or the company's path to it as a setting's
     * level names its record. A delete, a merge and its undo all write and match through here.
     */
    private function value(RecordReference $reference, Uuid $companyId, Uuid $id): string
    {
        return match ($reference->link) {
            RecordLink::Id => $id->toRfc4122(),
            RecordLink::CompanyPath => $companyId->toRfc4122().'/'.$id->toRfc4122(),
            RecordLink::IdList => self::unread($reference),
        };
    }

    /** A list of ids is read element by element, which no reference asks yet. */
    private static function unread(RecordReference $reference): never
    {
        throw new \LogicException(\sprintf('%s.%s names its records as %s, which the records engine does not read yet.', $reference->table, $reference->column, $reference->link->value));
    }
}
