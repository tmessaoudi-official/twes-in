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
 * « Ligne dans une autre unité que son stock »: no unit converts into another, so a sold line of a product whose stock
 * is kept, counted in another unit, moves nothing. By default the sale goes through and the line left out is said, as
 * it always did; a company wanting its stock exact refuses such a line when the document is validated or issued, never
 * at a draft. The key and the choices are written out because the label gate reads them from the source.
 */
final readonly class LineInOtherUnitSettings implements DeclaresSettings
{
    public const string KEY = 'stock.line_in_other_unit';
    public const string SAY = 'say';
    public const string REFUSE = 'refuse';

    public function settings(): iterable
    {
        yield new SettingDefinition('stock.line_in_other_unit', SettingType::Enum, 'say', SettingChain::Articles, [SettingLevel::Company], 'settings.stock.line_in_other_unit', MoveStockForDeliveryNotes::MODULE, choices: ['say', 'refuse']);
    }
}
