<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * An import whose rows change records already there reads a record's cells as its file writes them: « Annuler cet import »
 * compares them with what the file wrote, and puts back through the import itself the ones nothing changed since.
 */
interface ReadsImportedCells
{
    /**
     * @param list<string>          $columns
     * @param array<string, string> $named   the cells saying which of several the others speak of, by column: a product
     *                                       holds several packs, and a row writes the quantity of the one it names
     *
     * @return array<string, string>|null the cells by column, a column it does not read back left out (said then as not
     *                                    put back), or null when the record is gone or merged into another
     */
    public function cellsOf(Company $company, Uuid $id, array $columns, array $named = []): ?array;

    /**
     * The columns whose value is written only beside another cell of the row, which says what it speaks of: a pack's
     * quantity beside its code.
     *
     * @return array<string, string> the other column, by column
     */
    public function writtenBeside(): array;

    /**
     * @return list<string> the columns the import changes but never puts back, for something else takes them back (the
     *                      stock a file brought, by movements of its own)
     */
    public function notPutBack(): array;
}
