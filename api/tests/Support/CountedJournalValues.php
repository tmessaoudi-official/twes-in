<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Audit\Application\JournalValues;

/** A journal holding the values it is given, which counts each time it is asked to forget them. */
final class CountedJournalValues implements JournalValues
{
    public int $forgotten = 0;

    public function __construct(private readonly int $entries, private readonly int $values)
    {
    }

    public function held(): array
    {
        return ['entries' => $this->entries, 'values' => $this->values];
    }

    public function forget(): array
    {
        ++$this->forgotten;

        return $this->held();
    }
}
