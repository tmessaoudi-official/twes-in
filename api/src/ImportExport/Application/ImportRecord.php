<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application;

use App\ImportExport\Application\Notation\ImportNotation;

/**
 * One row of an import file, under the column keys of its header: only the columns the file has, each cell trimmed.
 * A column the file lacks and a cell it leaves blank read the same, as absent, which is what lets a partial file update
 * a few fields without clearing the rest (docs/SPEC.md § 7, 2026-09-19).
 */
final readonly class ImportRecord
{
    /** @param array<string, string> $values trimmed cells by column key */
    public function __construct(
        public int $line,
        public array $values,
        /** @var array{count: int, expected: int}|null the columns the row has values in past the header's, so it is refused */
        public ?array $overflow = null,
        /** Bytes the encoding the file is read in cannot read, so its cells are not text and are never read */
        public bool $unreadable = false,
        /** How the file writes its numbers and days: a CSV's the company's, a workbook's the default */
        public ImportNotation $notation = new ImportNotation(),
        /**
         * @var array<string, string> by column, the cell each value written back takes the place of: an import taken back
         *                            names what the file had left there, one of several codes, and puts a cell it had
         *                            filled back empty, a blank here emptying rather than keeping, which no file can say
         */
        public array $inPlaceOf = [],
    ) {
    }

    /**
     * The cell, or what the record holds where the row leaves it blank, but for a column the row empties: null.
     *
     * @template T
     *
     * @param T $kept
     *
     * @return string|T|null
     */
    public function or(string $key, mixed $kept): mixed
    {
        return $this->value($key) ?? (isset($this->inPlaceOf[$key]) ? null : $kept);
    }

    /** Whether the row empties the column, so a blank says to empty it rather than to keep what is there. */
    public function empties(string $key): bool
    {
        return null === $this->value($key) && isset($this->inPlaceOf[$key]);
    }

    /** The cell, or null when the file has no such column or leaves it blank. */
    public function value(string $key): ?string
    {
        $value = $this->values[$key] ?? '';

        return '' === $value ? null : $value;
    }
}
