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
 * What a scanned location code names when several establishments use it, as a code is unique only inside one: by
 * default the place of the establishment in hand, the one the screen already shows; a company wanting no guess asks
 * for the location's label, whose address names one place, whenever a code is shared. The screens read it with the
 * stock options. The key and the choices are written out because the label gate reads them from the source.
 */
final readonly class StockScanSettings implements DeclaresSettings
{
    public const string KEY = 'scan.shared_location_code';
    public const string IN_HAND = 'in_hand';
    public const string LABEL = 'label';

    public function settings(): iterable
    {
        yield new SettingDefinition('scan.shared_location_code', SettingType::Enum, 'in_hand', SettingChain::Articles, [SettingLevel::Company], 'settings.scan.shared_location_code', MoveStockForDeliveryNotes::MODULE, choices: ['in_hand', 'label']);
    }
}
