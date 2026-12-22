<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

/** The numbering one document type starts with; a company's own series are its settings afterwards. */
final readonly class PresetNumbering
{
    public function __construct(public string $format, public string $reset)
    {
    }
}
