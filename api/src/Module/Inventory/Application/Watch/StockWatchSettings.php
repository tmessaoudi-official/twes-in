<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Watch;

use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;

/**
 * The thresholds of what the stock puts on « À surveiller » (docs/SPEC.md § 7, 2026-09-24 12:10), each a company
 * setting: a dated lot is watched this many days before it expires, a product whose stock at the pace of the last
 * days the company chose (30 unless it chose otherwise) lasts fewer days than it takes to restock, and, where the company gives one, the reorder point of a product
 * that has none of its own in an establishment where its stock is kept. That default is off unless the company
 * switches it on, so a product with no point raises nothing, as it always did; a quantity alone cannot say « none »,
 * zero being a point a company may want.
 */
final readonly class StockWatchSettings implements DeclaresSettings
{
    public const string LOT_EXPIRY_DAYS = 'watch.lot_expiry_days';
    public const string LEAD_DAYS = 'watch.lead_days';
    public const string PACE_DAYS = 'watch.pace_days';
    public const string DEFAULT_REORDER_POINT_APPLIES = 'stock.default_reorder_point_applies';
    public const string DEFAULT_REORDER_POINT = 'stock.default_reorder_point';
    /** A reorder point is a quantity, NUMERIC(14,3). */
    private const string QUANTITY_MAX = '99999999999.999';

    public function settings(): iterable
    {
        $company = [SettingLevel::Company];

        yield new SettingDefinition(self::LOT_EXPIRY_DAYS, SettingType::Int, 30, SettingChain::Articles, $company, 'settings.watch.lot_expiry_days', MoveStockForDeliveryNotes::MODULE, min: 1, max: 365);
        yield new SettingDefinition(self::LEAD_DAYS, SettingType::Int, 7, SettingChain::Articles, $company, 'settings.watch.lead_days', MoveStockForDeliveryNotes::MODULE, min: 1, max: 90);
        yield new SettingDefinition(self::PACE_DAYS, SettingType::Int, 30, SettingChain::Articles, $company, 'settings.watch.pace_days', MoveStockForDeliveryNotes::MODULE, min: 7, max: 365);
        yield new SettingDefinition(self::DEFAULT_REORDER_POINT_APPLIES, SettingType::Bool, false, SettingChain::Articles, $company, 'settings.watch.default_reorder_point_applies', MoveStockForDeliveryNotes::MODULE);
        yield new SettingDefinition(self::DEFAULT_REORDER_POINT, SettingType::Decimal, '0', SettingChain::Articles, $company, 'settings.watch.default_reorder_point', MoveStockForDeliveryNotes::MODULE, min: '0', max: self::QUANTITY_MAX);
    }

    /**
     * The point a product with none of its own in an establishment is reordered at, to three decimals as a point is
     * kept, or null where the company gives none. Read by both who say it, « À surveiller » and the fall told to the
     * stock's keepers, so the two never disagree.
     */
    public static function defaultReorderPoint(ReadSetting $settings, Company $company): ?string
    {
        $context = new SettingContext($company);
        if (true !== $settings->value($context, self::DEFAULT_REORDER_POINT_APPLIES)) {
            return null;
        }
        $quantity = $settings->value($context, self::DEFAULT_REORDER_POINT);

        return \is_string($quantity) && is_numeric($quantity) ? new Number($quantity)->round(3)->value : throw new \LogicException('A reorder point is a number.');
    }
}
