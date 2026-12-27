<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\Intl\CurrencyWordsCatalogue;
use App\Shared\Infrastructure\Intl\JsonCurrencyWords;

/** The currencies' words the application really ships, for tests that should not invent a currency. */
final class ShippedCurrencyWords
{
    public static function catalogue(): CurrencyWordsCatalogue
    {
        return new JsonCurrencyWords(\dirname(__DIR__, 2).'/config/currencies.json');
    }
}
