<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

/**
 * A column that names a subject's records, declared by the module owning the column, through a foreign key or not, and
 * what deleting, restoring and merging do about it. A delete, the « Récemment supprimés » page, a merge and an import's
 * undo all read the same declaration, so a record is « used » in one sense everywhere.
 *
 * A merge may move only some of the rows naming the record that goes: those whose `$movesWhereColumn` holds one of
 * `$movesWhereValues` (a draft), while the others stay with it, sealed (an issued document, a movement).
 *
 * A column naming rows of several tables names this subject's only on the rows whose `$whereColumn` holds
 * `$whereValue`: a setting's `level_id` names a product where its `level` is `product`.
 *
 * A row naming the record kept, dated by `$transactingAt` at or after a merge and no longer one a merge would move,
 * is the record kept trading since (goods received, an expense in the books): the merge is then no longer undone. Rows
 * whose `$notTradingColumn` holds one of `$notTradingValues` are the merge's own doing (the goods it carried), not a trade.
 *
 * A column may name a row that belongs to the record rather than the record itself (a line's tax names the line, whose
 * `$belowColumn` in `$belowTable` names the invoice): it then names the record through that row.
 */
final readonly class RecordReference
{
    /**
     * @param list<string> $movesWhereValues
     * @param list<string> $twinColumns
     * @param list<string> $notTradingValues
     * @param list<string> $movesAlsoWhereValues
     */
    private function __construct(
        public string $table,
        public string $column,
        public ?string $subject,
        public RecordUse $onDelete,
        public RecordMerge $onMerge,
        public RecordLink $link,
        public string $why,
        public ?string $movesWhereColumn = null,
        public array $movesWhereValues = [],
        public ?string $whereColumn = null,
        public ?string $whereValue = null,
        public array $twinColumns = [],
        public ?string $transactingAt = null,
        public ?string $parentTable = null,
        public ?string $parentKey = null,
        public ?string $notTradingColumn = null,
        public array $notTradingValues = [],
        public ?string $belowTable = null,
        public ?string $belowColumn = null,
        /** The column an import writes its id into on the rows it makes, which « Annuler cet import » takes as the import's own. */
        public ?string $importRunColumn = null,
        /** A second column the moving rows must also hold one of `$movesAlsoWhereValues` in, read where the first is. */
        public ?string $movesAlsoWhereColumn = null,
        public array $movesAlsoWhereValues = [],
        /** Of a table whose records are merged as aliases, whether only the aliases' rows are read, or all but theirs; null for every row. */
        public ?bool $aliases = null,
        /** The column saying where the row stands among those of its record, which belongs to that record's order; null for none. */
        public ?string $rankColumn = null,
        /** Whether a save of the row holds it before the record its column names, as a merge must then. */
        public bool $heldFirst = false,
    ) {
        foreach ([$table, $column, $subject ?? 'any', $movesWhereColumn ?? 'none', $whereColumn ?? 'none', $transactingAt ?? 'none', $parentTable ?? 'none', $parentKey ?? 'none', $notTradingColumn ?? 'none', $belowTable ?? 'none', $belowColumn ?? 'none', $importRunColumn ?? 'none', $movesAlsoWhereColumn ?? 'none', ...$twinColumns] as $name) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a name the records engine may write into SQL.', $name));
            }
        }
        if (null === $subject && RecordUse::Ignored !== $onDelete) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a column that never names a subject may leave its subject unsaid.', $table, $column));
        }
    }

    /** A row naming the record makes it used: the delete is refused and says how many rows name it. */
    public static function uses(string $table, string $column, string $subject, RecordMerge $onMerge, string $why, RecordLink $link = RecordLink::Id): self
    {
        return new self($table, $column, $subject, RecordUse::Uses, $onMerge, $link, $why);
    }

    /** A row naming the record belongs to it: it goes with the record, is copied, and comes back with it. */
    public static function owned(string $table, string $column, string $subject, RecordMerge $onMerge, string $why, RecordLink $link = RecordLink::Id): self
    {
        return new self($table, $column, $subject, RecordUse::Owned, $onMerge, $link, $why);
    }

    /** The column is emptied when the record goes, and filled again when it is restored. */
    public static function cleared(string $table, string $column, string $subject, RecordMerge $onMerge, string $why, RecordLink $link = RecordLink::Id): self
    {
        return new self($table, $column, $subject, RecordUse::Cleared, $onMerge, $link, $why);
    }

    /** The column only places the row on the record: always emptied when it goes, filled again when it is restored. */
    public static function placed(string $table, string $column, string $subject, string $why): self
    {
        return new self($table, $column, $subject, RecordUse::Placed, RecordMerge::Ignored, RecordLink::Id, $why);
    }

    /**
     * The column never names the subject, or names it only as history (the audit's), which neither a delete nor a merge
     * changes; null for every subject at once.
     */
    public static function ignored(string $table, string $column, ?string $subject, string $why): self
    {
        return new self($table, $column, $subject, RecordUse::Ignored, RecordMerge::Ignored, RecordLink::Id, $why);
    }

    /** Whether it holds a subject's records under one another, a merge moving those under one to the record kept. */
    public function isTreeLink(): bool
    {
        return $this->table === $this->subject && \in_array($this->onMerge, [RecordMerge::Moves, RecordMerge::MovesOrDrops], true);
    }

    /**
     * Only the rows whose column holds one of the values move in a merge; the others stay with the merged-away record.
     *
     * @param list<string> $values
     */
    public function movingOnlyWhere(string $column, array $values): self
    {
        if (RecordMerge::Moves !== $this->onMerge || [] === $values) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a reference that moves in a merge moves some rows, named by at least one value.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $column, $values, $this->whereColumn, $this->whereValue, $this->twinColumns, $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /**
     * Of the rows `movingOnlyWhere` moves, only those whose column also holds one of the values: a draft that is an invoice,
     * while a draft credit note stays with the issued invoice it corrects.
     *
     * @param list<string> $values
     */
    public function andOnlyWhere(string $column, array $values): self
    {
        if (null === $this->movesWhereColumn || null !== $this->movesAlsoWhereColumn || [] === $values) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: a second condition narrows the rows a first one moves, once, by at least one value.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, $this->twinColumns, $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $column, $values);
    }

    /**
     * The other columns that, with this one, make a row the record kept may already have a twin of: a merge drops the
     * merged-away record's twin instead of moving it.
     */
    public function droppingTwinsBy(string ...$columns): self
    {
        if (RecordMerge::MovesOrDrops !== $this->onMerge || [] === $columns) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a reference that drops its twins in a merge says what makes one, by at least one column.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, array_values($columns), $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /** The column names the subject only on the rows whose other column holds the value: the rest name other tables. */
    public function where(string $column, string $value): self
    {
        if (null === $this->subject) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: a column said of every subject names none of them on some rows only.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $column, $value, $this->twinColumns, $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /**
     * The row belongs to a document whose own row says what it is and when it was made (a line and its invoice): the
     * columns `movingOnlyWhere` and `transactingAt` then name are the document's, found by its key on this row.
     */
    public function through(string $parentTable, string $parentKey): self
    {
        if (null !== $this->movesWhereColumn || null !== $this->transactingAt) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: say the document a row belongs to before its columns.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, $this->twinColumns, $this->transactingAt, $parentTable, $parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /**
     * Rows naming the record kept and dated by the column at or after a merge, outside what a merge moves, mean it traded
     * since; those whose `$unlessColumn` holds one of `$unlessValues` do not.
     *
     * @param list<string> $unlessValues
     */
    public function transactingAt(string $column, ?string $unlessColumn = null, array $unlessValues = []): self
    {
        if (RecordUse::Ignored === $this->onDelete) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: a column that names no record says no trade of one.', $this->table, $this->column));
        }
        if ((null === $unlessColumn) !== ([] === $unlessValues)) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: rows that are no trade are named by a column and at least one of its values.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, $this->twinColumns, $column, $this->parentTable, $this->parentKey, $unlessColumn, $unlessValues, $this->belowTable, $this->belowColumn, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /**
     * A row an import made carries the import's id in `$column`: « Annuler cet import » takes the rows of that import
     * as belonging to the record it created, and they go with it, while every other row still uses it.
     */
    public function importedBy(string $column): self
    {
        if (RecordUse::Uses !== $this->onDelete || RecordLink::Id !== $this->link) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a column holding the id of a record it uses is written by an import.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, $this->twinColumns, $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $this->belowTable, $this->belowColumn, $column, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }

    /**
     * The rows of this reference one import made, belonging to the record for that import's undo: owned, and only those.
     */
    public function rowsOfImport(string $runId): self
    {
        if (null === $this->importRunColumn || null === $this->subject) {
            throw new \LogicException(\sprintf('%s.%s is not written by an import.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, RecordUse::Owned, $this->onMerge, $this->link, $this->why, null, [], $this->importRunColumn, $runId, [], null, $this->parentTable, $this->parentKey, null, [], $this->belowTable, $this->belowColumn);
    }

    /**
     * The same reference on the records still standing: one merged away is shown on no screen and changed by nobody, so
     * what it names is neither used by it nor counted with what a person sees.
     */
    public function leavingAliasesOut(): self
    {
        return clone($this, ['aliases' => false]);
    }

    /**
     * The rows stand in an order of their own under the record, by this column: one put back beside others takes the
     * rank of the one it stands in for. Said last, once what makes a twin is.
     */
    public function rankedBy(string $column): self
    {
        if ([] === $this->twinColumns || 1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $column)) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only rows a merge drops as twins say, by a column, how they are ranked.', $this->table, $this->column));
        }

        return clone($this, ['rankColumn' => $column]);
    }

    /**
     * The row is a record of its own, which every save holds before it names another through this column: a merge holds it
     * before the records too, or each would wait for what the other holds. A document that moves for some of its states
     * only is held first without saying so, and what belongs to the record is held after it.
     */
    public function heldFirst(): self
    {
        if (RecordLink::Id !== $this->link || $this->table === $this->subject || RecordUse::Owned === $this->onDelete || !\in_array($this->onMerge, [RecordMerge::Moves, RecordMerge::MovesOrDrops], true)) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a record of another kind, whose link a merge moves, is held before the one it names.', $this->table, $this->column));
        }

        return clone($this, ['heldFirst' => true]);
    }

    /** The same reference on the records merged away alone, whose link a delete empties without a word, put back with it. */
    public function ofAliasesAlone(): self
    {
        return clone($this, ['aliases' => true]);
    }

    /**
     * The column names a row of `$table`, one of those owned by the record through `$column`, rather than the record: a
     * line's tax, which goes with the line, deleted before it and put back after it.
     */
    public function below(string $table, string $column): self
    {
        if (RecordLink::Id !== $this->link || null === $this->subject || null !== $this->parentTable) {
            throw new \InvalidArgumentException(\sprintf('%s.%s: only a column holding the id of a row of one subject\'s records names it through that row.', $this->table, $this->column));
        }

        return new self($this->table, $this->column, $this->subject, $this->onDelete, $this->onMerge, $this->link, $this->why, $this->movesWhereColumn, $this->movesWhereValues, $this->whereColumn, $this->whereValue, $this->twinColumns, $this->transactingAt, $this->parentTable, $this->parentKey, $this->notTradingColumn, $this->notTradingValues, $table, $column, $this->importRunColumn, $this->movesAlsoWhereColumn, $this->movesAlsoWhereValues);
    }
}
