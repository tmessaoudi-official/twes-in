<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\StockSettings;

use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;

/**
 * Where a sale takes its goods from in an establishment, and where what no place holds is counted. By default the
 * product's homes empty in their order before the default location, and a shortage goes on the main home, where the
 * product lives; a shop receiving at its default location may empty that first, and one counting shortages where the
 * goods arrive may put them there. The key and the choices are written out because the label gate reads them from the
 * source.
 */
final readonly class StockPlaceSettings implements DeclaresSettings
{
    public const string EXIT_ORDER = 'stock.exit_order';
    public const string HOMES_FIRST = 'homes_first';
    public const string DEFAULT_FIRST = 'default_first';
    public const string SHORTAGE_PLACE = 'stock.shortage_place';
    public const string MAIN = 'main';
    public const string DEFAULT = 'default';

    public function settings(): iterable
    {
        yield new SettingDefinition('stock.exit_order', SettingType::Enum, 'homes_first', SettingChain::Articles, [SettingLevel::Company], 'settings.stock.exit_order', MoveStockForDeliveryNotes::MODULE, choices: ['homes_first', 'default_first']);
        yield new SettingDefinition('stock.shortage_place', SettingType::Enum, 'main', SettingChain::Articles, [SettingLevel::Company], 'settings.stock.shortage_place', MoveStockForDeliveryNotes::MODULE, choices: ['main', 'default']);
    }
}
