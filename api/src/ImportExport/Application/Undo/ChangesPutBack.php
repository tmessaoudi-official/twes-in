<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use Symfony\Component\Uid\Uuid;

/**
 * What putting back an import's changes did, cell by cell, so a second try at what was refused is told with the first.
 * A cell is keyed by its record's id and its column.
 */
final readonly class ChangesPutBack
{
    /**
     * @param array<string, string>                                                                                                                                     $records the records written, named as they were before, by id
     * @param array<string, true>                                                                                                                                       $written the cells that ended at the value wanted
     * @param array<string, array{label: string, column: ?string, reason: string}>                                                                                      $kept    the cells left as they are
     * @param array<string, array{label: string, column: string, code: string, params: array<string, string|int>}>                                                      $noted   what the values written say
     * @param array<string, list<array{id: Uuid, label: string, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> $refused the changes the rules refused, to try again, by table, in the order they were tried
     */
    public function __construct(
        public array $records = [],
        public array $written = [],
        public array $kept = [],
        public array $noted = [],
        public array $refused = [],
    ) {
    }

    /** This try with a second one at what it was refused: a cell that one wrote is kept no more, the rest is said as first. */
    public function with(self $again): self
    {
        return new self(
            $this->records + $again->records,
            $this->written + $again->written,
            array_diff_key($this->kept, array_diff_key($again->written, $again->kept)),
            $this->noted + $again->noted,
            $again->refused,
        );
    }
}
