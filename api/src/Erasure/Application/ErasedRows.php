<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

/**
 * Rows a part of « Effacer des données » takes from one table: those of the company its condition picks, or, for rows
 * that belong to others, those whose column names one of the rows taken above them. Every row a cascade would take with
 * them is a step of its own, so that the copy holds it (ErasureCoverage checks it against the database).
 *
 * The condition is SQL over the table's own columns, written by the module that owns the table; the erasure adds the
 * company itself, so no condition may leave it out.
 *
 * Where the part archives, a row that something staying names is switched off instead of taken (ErasureReference::archive).
 */
final readonly class ErasedRows
{
    private function __construct(
        public string $part,
        public string $table,
        public string $where,
        public ?string $parentTable,
        public ?string $parentColumn,
        public ?string $counted,
        public ?string $live,
        public ?string $archived = null,
        public bool $byPath = false,
    ) {
        foreach ([$table, $parentTable ?? 'none', $parentColumn ?? 'none'] as $name) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a table name and column the erasure may write into SQL.', $name));
            }
        }
    }

    /**
     * @param string  $counted the preview's word for these rows, which several steps may share (« brouillons »)
     * @param ?string $live    the kind open screens reload on when these rows go or come back
     */
    public static function of(string $part, string $table, string $where, ?string $counted = null, ?string $live = null): self
    {
        return new self($part, $table, $where, null, null, $counted, $live);
    }

    /**
     * The rows of a table whose column names a row the same part takes from another, declared by another module: what
     * belongs to the vendors erased is known to the module that keeps it, not to theirs.
     */
    public static function under(string $part, string $parentTable, string $table, string $column, string $where = 'true', ?string $counted = null, ?string $live = null): self
    {
        return new self($part, $table, $where, $parentTable, $column, $counted, $live);
    }

    /** The rows of a table whose column names one of these rows, and that go with them. */
    public function child(string $table, string $column, string $where = 'true', ?string $counted = null, ?string $live = null): self
    {
        return self::under($this->part, $this->table, $table, $column, $where, $counted, $live);
    }

    /**
     * The rows of a table that names one of these by its company's path, `<company>/<id>`, in a text column, as a
     * setting names the record it is kept for.
     */
    public function childByPath(string $table, string $column, string $where): self
    {
        return new self($this->part, $table, $where, $this->table, $column, null, null, null, true);
    }

    /**
     * These rows, those that something staying names switched off instead of taken. Their table has `is_active`,
     * `version` and `merged_into_id`: a row merged into another is shown by no list, so none is counted.
     *
     * @param string $counted the preview's word for the ones switched off
     */
    public function archiving(string $counted): self
    {
        return new self($this->part, $this->table, $this->where, $this->parentTable, $this->parentColumn, $this->counted, $this->live, $counted, $this->byPath);
    }
}
