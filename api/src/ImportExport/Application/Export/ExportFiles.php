<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportColumn;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetWriter;
use App\Shared\Application\Spreadsheet\UnwritableSpreadsheet;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Tenancy\Domain\Model\Company;

/**
 * A list as a file, under the search, filters and order its screen shows: named when it is asked, so a period refused is
 * said at once, and written row by row to a path by whoever makes it (the import worker), so a list of any length costs
 * one row of memory.
 */
final readonly class ExportFiles
{
    public function __construct(private SpreadsheetWriter $writer, private ImportCatalogue $imports)
    {
    }

    /**
     * The name the file goes out with: a file always asked for a period is named after it, its period read before a
     * row is.
     *
     * @throws InvalidFilter when the period asked is not one the file is made for
     */
    public function name(DeclaresExport $declaration, string $subject, ExportQuery $query, SpreadsheetFormat $format): string
    {
        return $declaration instanceof ExportsAPeriod
            ? $declaration->period($query)->fileName($subject, $format)
            : \sprintf('%s.%s', $subject, $format->extension());
    }

    /**
     * Writes the file to `$path` (a .xlsx is a zip archive, which has to be seekable).
     *
     * @throws InvalidFilter         when the list has no such filter, which the writer reads lazily with the rows
     * @throws UnwritableSpreadsheet when the file could not be written
     */
    public function write(DeclaresExport $declaration, string $subject, Company $company, ExportQuery $query, SpreadsheetFormat $format, string $path): void
    {
        $columns = $declaration->columns($company);
        $rows = (static function () use ($declaration, $company, $query, $columns): \Generator {
            yield $columns;
            yield from $declaration->rows($company, $query);
        })();
        try {
            $this->writer->write($path, $format, $rows, $this->codesOf($subject, $company, $columns));
        } catch (UnwritableSpreadsheet $failure) {
            // The writer wraps whatever stops it: a filter the list does not have is the caller's, said as such.
            throw $failure->getPrevious() instanceof InvalidFilter ? $failure->getPrevious() : $failure;
        }
    }

    /**
     * The columns kept as typed: a file of a subject that is also imported is one a person edits and imports back, so
     * its codes are formatted as Text, as the template formats them, and a « 0012 » typed there comes back as typed.
     *
     * @param list<string> $columns
     *
     * @return list<int>
     */
    private function codesOf(string $subject, Company $company, array $columns): array
    {
        if (!\in_array($subject, $this->imports->keys(), true)) {
            return [];
        }
        // Read from the declaration: the export's own module was checked before a row was read.
        $imported = $this->imports->declaration($subject)->subjectFor($company)->columns;
        $codes = \array_map(static fn (ImportColumn $column): string => $column->key, array_filter($imported, static fn (ImportColumn $column): bool => $column->code));

        return array_keys(array_intersect($columns, $codes));
    }
}
