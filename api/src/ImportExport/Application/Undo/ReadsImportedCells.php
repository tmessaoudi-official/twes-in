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
     * @param list<string> $columns
     *
     * @return array<string, string>|null the cells by column, a column it does not read back left out (said then as not
     *                                    put back), or null when the record is gone or merged into another
     */
    public function cellsOf(Company $company, Uuid $id, array $columns): ?array;

    /**
     * @return list<string> the columns the import changes but never puts back, for something else takes them back (the
     *                      stock a file brought, by movements of its own)
     */
    public function notPutBack(): array;
}
