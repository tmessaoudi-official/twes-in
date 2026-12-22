<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\StockSettings;

use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;

/**
 * Whether goods in quarantine count as on hand where the stock is judged against what can be sold: the reorder point's
 * alert and effect, « À surveiller »'s reorder point and days left, and what a document, a product's substitutes and the
 * customer screen say there is. By default they are left out, as they wait for a
 * decision; a shop whose quarantine is goods to check that nearly always come back counts them, so putting them aside
 * raises nothing. A delivery never takes from quarantine in either choice. The key and the choices are written out
 * because the label gate reads them from the source.
 */
final readonly class StockQuarantineSettings implements DeclaresSettings
{
    public const string KEY = 'stock.quarantine_on_hand';
    public const string LEFT_OUT = 'left_out';
    public const string COUNTED = 'counted';

    public function settings(): iterable
    {
        yield new SettingDefinition('stock.quarantine_on_hand', SettingType::Enum, 'left_out', SettingChain::Articles, [SettingLevel::Company], 'settings.stock.quarantine_on_hand', MoveStockForDeliveryNotes::MODULE, choices: ['left_out', 'counted']);
    }

    /** Whether the company counts what waits in quarantine as on hand; a static reader, as the catalog builds this class. */
    public static function counted(ReadSetting $settings, Company $company): bool
    {
        return self::COUNTED === $settings->value(new SettingContext($company), self::KEY);
    }
}
