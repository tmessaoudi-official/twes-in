<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxComponent;

final readonly class TaxComponentDraft
{
    /** @param array<array-key, mixed> $names the name in other languages documents print in, by language */
    public function __construct(
        public string $code,
        public string $name,
        public string $family,
        public ?string $rate,
        public ?string $amount,
        public ?string $threshold,
        public bool $entersVatBase,
        public bool $isDefault,
        public ?string $exemptionMention,
        public int $sortOrder,
        public array $names = [],
        public ?string $salesAccount = null,
        public ?string $purchasesAccount = null,
    ) {
    }
}
