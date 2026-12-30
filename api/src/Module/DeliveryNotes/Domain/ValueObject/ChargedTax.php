<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\ValueObject;

/** What an issued invoice charged of one tax on a line, which a note handing over its goods says as the invoice does, whatever the tax became since. */
final readonly class ChargedTax
{
    /** @param string $rate a percentage with three decimals */
    public function __construct(public string $code, public string $rate, public bool $entersVatBase)
    {
    }
}
