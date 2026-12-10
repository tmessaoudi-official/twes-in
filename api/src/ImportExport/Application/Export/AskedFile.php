<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * A made file as it was asked for: its name, and the parameters the worker makes it under, which may say more than
 * the address did (a report of today keeps the day it was asked on, so a file made after midnight is still that day's).
 */
final readonly class AskedFile
{
    /** @param array<array-key, mixed> $query */
    public function __construct(public string $fileName, public array $query)
    {
    }
}
