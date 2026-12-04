<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ShortSales;

use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;

/**
 * « Lot nommé indisponible »: a sold line naming its lot takes that lot and no other, so what the lot does not hold where
 * the goods leave, or all of it when the lot expired unreleased, moves nothing. By default the sale goes through and
 * that is said, as it always did; a company wanting every lot exact refuses the sale when the document is validated or
 * issued, read under the stock's locks, never at a draft. Another lot is never taken in its place. The key and the
 * choices are written out because the label gate reads them from the source.
 */
final readonly class NamedLotSettings implements DeclaresSettings
{
    public const string KEY = 'stock.named_lot_unavailable';
    public const string SAY = 'say';
    public const string REFUSE = 'refuse';

    public function settings(): iterable
    {
        yield new SettingDefinition('stock.named_lot_unavailable', SettingType::Enum, 'say', SettingChain::Articles, [SettingLevel::Company], 'settings.stock.named_lot_unavailable', MoveStockForDeliveryNotes::MODULE, choices: ['say', 'refuse']);
    }
}
