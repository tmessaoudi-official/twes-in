<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use Symfony\Component\Uid\Uuid;

/**
 * A change a module's merge effects make to rows beyond pointing them elsewhere, noted under the merge like every link it
 * moves, so undoing the merge puts it back with them: a contact that was its customer's main one, moved under a customer
 * that has its own, is no longer the main one. A delete's effects (`RemovalEffects`) note theirs under the removal the
 * same way, and its restore reads them back (`noted`) to put back what still stands as the delete left it.
 */
interface MergeChanges
{
    /**
     * Sets the column of the company's rows given, a value as PostgreSQL reads it from text, noting what each held.
     *
     * @param list<Uuid> $rowIds
     */
    public function set(Uuid $companyId, Uuid $mergeId, string $table, string $column, array $rowIds, string $value): void;

    /**
     * Before the application itself gives a row's column another value, as a rank closed up once the row before it has
     * gone: the merges that noted the value it holds read the new one, since nobody changed it.
     */
    public function rewriting(Uuid $companyId, string $table, string $column, Uuid $rowId, string $value): void;

    /**
     * What was noted under the removal for that table and column: each row's value before, as text, and the value set.
     *
     * @return array<string, array{from: ?string, to: string}> by row id
     */
    public function noted(Uuid $companyId, Uuid $removalId, string $table, string $column): array;
}
