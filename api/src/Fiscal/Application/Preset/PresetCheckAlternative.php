<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

use App\Fiscal\Domain\ValueObject\IdentifierCheck;

/**
 * A second way a number passes its check, for the numbers starting with a prefix, as a country's research sources one:
 * La Poste's establishments, numbered outside Luhn (docs/fiscal/FR.md § 5). Beside the identifier's own check, never
 * instead of it.
 */
final readonly class PresetCheckAlternative
{
    public function __construct(
        public string $prefix,
        public IdentifierCheck $check,
    ) {
    }

    public function accepts(string $value): bool
    {
        return str_starts_with($value, $this->prefix) && $this->check->accepts($value);
    }
}
