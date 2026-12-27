<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Infrastructure;

/** What each step of an ErasurePlan found, by its position there: the rows it takes and those it switches off. */
final class PickedRows
{
    /** @var array<int, list<string>> the ids taken */
    public private(set) array $taken = [];
    /** @var array<int, int> how many of them a person is told, those merged into another left out */
    public private(set) array $counted = [];
    /** @var array<int, list<string>> the ids switched off */
    public private(set) array $switchedOff = [];

    /**
     * @param list<string> $taken
     * @param list<string> $switchedOff
     */
    public function take(int $position, array $taken, ?int $counted = null, array $switchedOff = []): void
    {
        $this->taken[$position] = $taken;
        $this->counted[$position] = $counted ?? \count($taken);
        $this->switchedOff[$position] = $switchedOff;
    }
}
