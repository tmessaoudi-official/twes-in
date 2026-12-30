<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

use Symfony\Component\Uid\Uuid;

/** Takes the rows a part declares, keeps them as a copy, puts them back, and lets the copy go. */
interface ErasureStore
{
    /**
     * How many rows the steps would take now, by part and by the word they count under.
     *
     * @param list<ErasedRows>       $steps
     * @param list<ErasureReference> $references
     *
     * @return array<string, array<string, int>>
     */
    public function count(Uuid $companyId, array $steps, array $references): array;

    /**
     * Holds until the transaction ends the rows the steps would take, before anything else is done with the company's data.
     *
     * @param list<ErasedRows>       $steps
     * @param list<ErasureReference> $references
     */
    public function hold(Uuid $companyId, array $steps, array $references): void;

    /**
     * Takes the rows at once, copying each under the erasure as it goes, empties the links that named them, and switches
     * off the records that something staying names.
     *
     * @param list<ErasedRows>       $steps
     * @param list<ErasureReference> $references
     *
     * @return array<string, array<string, int>> how many went, as count() says it
     */
    public function erase(Uuid $companyId, Uuid $erasureId, array $steps, array $references): array;

    /**
     * Puts every copied row back, fills the links again and switches on what was switched off, unless someone did or it
     * was merged into another since; all or nothing, and lets the copy go.
     *
     * @param list<ErasureReference> $references
     *
     * @throws ErasureConflict     when something made since stands in a row's way
     * @throws ErasureNamesDeleted when a record a row names was deleted since
     */
    public function restore(Uuid $companyId, Uuid $erasureId, array $references): void;

    /**
     * Deletes the copy, and says which stored files only it still named.
     *
     * @param list<NamedFile> $files
     *
     * @return list<Uuid>
     */
    public function forget(Uuid $companyId, Uuid $erasureId, array $files): array;
}
