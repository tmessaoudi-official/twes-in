<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use Symfony\Component\Uid\Uuid;

/**
 * What « Annuler cet import » did: the records the file created that nothing used went to the bin under `removal`,
 * those something used since stayed, each with what names it; the rows it created that are no record a person deletes
 * (a product's link to a vendor) went too, or stayed with why; the stock it brought was taken back where nothing came
 * to stand on it, and a product's cost the goods had moved stays, its product named in `costsKept`. What the file
 * changed in `updated` records was written back as it was, in `changesPutBack`, but in `changesKept`: a cell changed
 * since (`changed_since`), a record gone since (`gone`, no column), a value refused today (`refused`). What a value
 * written back leads to (the drafts a regime refuses) is in `changesNoted`, as an import's report notes it. A run kept
 * before its changes were has the three empty, and its `updated` records stay as the file left them.
 */
final readonly class ImportUndone
{
    /**
     * @param list<array{id: string, label: string}>                                                               $removed
     * @param list<array{id: string, label: string, uses: list<array{table: string, column: string, count: int}>}> $kept
     * @param list<array{label: string, reason: string}>                                                           $rowsKept
     * @param list<array{reference: string, location: string, quantity: string}>                                   $stockTakenBack
     * @param list<array{reference: string, location: string, reason: string}>                                     $stockKept
     * @param list<string>                                                                                         $costsKept
     * @param list<string>                                                                                         $changesPutBack
     * @param list<array{label: string, column: ?string, reason: string}>                                          $changesKept
     * @param list<array{label: string, column: string, code: string, params: array<string, string|int>}>          $changesNoted
     */
    public function __construct(
        public ?Uuid $removal,
        public array $removed,
        public array $kept,
        public array $rowsKept,
        public array $stockTakenBack,
        public array $stockKept,
        public array $costsKept,
        public int $updated,
        public array $changesPutBack = [],
        public array $changesKept = [],
        public array $changesNoted = [],
    ) {
    }
}
