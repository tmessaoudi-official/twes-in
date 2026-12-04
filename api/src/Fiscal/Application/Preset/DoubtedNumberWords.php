<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

/** The « À vérifier » line a record with a mark carries for a number kept with a letter outside its part's set. */
interface DoubtedNumberWords
{
    /** @param list<string> $parts the parts doubted, in the preset's order */
    public function line(PresetIdentifier $identifier, string $value, array $parts): string;
}
