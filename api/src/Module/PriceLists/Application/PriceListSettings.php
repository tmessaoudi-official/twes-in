<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Which of two price lists of the same kind (two for the customer, two for its group, two for everyone) prices a product
 * both hold: the lower price by default, as before the setting, so a customer is never charged more for a second list
 * made; or the higher, for a company whose later lists are surcharges. Either way the answer never depends on the order
 * the lists were made in. ResolveUnitPrice reads it. The key and choices are written out, as the label gate reads them
 * from the source. Declared after whether a credit note starts with its goods back in stock (-155), on a row of its own.
 */
#[AsTaggedItem(priority: -156)]
final readonly class PriceListSettings implements DeclaresSettings
{
    public const string SAME_KIND_TIE = 'price_list.same_kind_tie';

    /** The module's key, as PriceListsModule declares it. */
    private const string MODULE = 'price_lists';

    public function settings(): iterable
    {
        yield new SettingDefinition('price_list.same_kind_tie', SettingType::Enum, 'lowest', SettingChain::Parties, [SettingLevel::Company], 'settings.price_list.same_kind_tie', self::MODULE, choices: ['lowest', 'highest']);
    }
}
