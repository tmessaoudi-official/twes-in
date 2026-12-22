<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application;

/** How many decimals a currency has: 3 for the dinar, 2 for the euro, 0 for the yen. */
interface CurrencyScales
{
    /** @throws \InvalidArgumentException when ISO 4217 has no such currency: ask `knows` first of a code a person sends */
    public function of(string $currency): int;

    /** Whether ISO 4217 has this currency: three capitals are only the shape of a code. */
    public function knows(string $currency): bool;
}
