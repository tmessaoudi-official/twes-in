<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Intl;

use App\Shared\Domain\ValueObject\Currency\CurrencyWords;

/**
 * Every currency's words for the amount in words, data rather than code: a new currency is an entry and its nouns,
 * the grammar that counts with them staying AmountInWords'.
 */
interface CurrencyWordsCatalogue
{
    /** Its words, or null for a currency the catalogue does not hold. */
    public function of(string $currency): ?CurrencyWords;

    /** @return list<string> every currency it holds, as ISO 4217 codes */
    public function currencies(): array;
}
