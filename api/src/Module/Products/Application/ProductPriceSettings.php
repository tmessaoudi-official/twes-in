<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Module\Products\Domain\ValueObject\MarginKept;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;

/**
 * What a receipt that moves a product's cost does to its price: the company's choice, a category's when it prices its
 * own way. Offering by default, so a margin never moves without a word and no shelf price moves without someone
 * deciding. Then what putting back a price that followed its cost leaves: the review closed, the price kept as
 * « Garder le prix » would, by default, or the review open again against the cost that price was set against. Then what
 * a price moved with its cost keeps, adjusted or followed: the margin's rate, by default, as before the setting, or its
 * amount, for a shop pricing by what it earns on each piece. The keys and the choices are written out because the label
 * gate reads them from the source.
 */
final readonly class ProductPriceSettings implements DeclaresSettings
{
    public const string ON_COST_CHANGE = 'article.price_on_cost_change';

    /** What « Annuler » after a followed price leaves: the review closed, the price kept, or the review open again. */
    public const string AFTER_RESTORE = 'article.after_price_restore';

    /** What a price moved with its cost keeps: the margin's rate or its amount. */
    public const string KEEPS = 'article.price_follow_keeps';
    private const string MODULE = 'products';

    public function settings(): iterable
    {
        yield new SettingDefinition('article.price_on_cost_change', SettingType::Enum, PriceOnCostChange::Offer->value, SettingChain::Articles, [SettingLevel::Company, SettingLevel::ProductCategory], 'settings.article.price_on_cost_change', self::MODULE, choices: ['offer', 'keep', 'follow']);
        yield new SettingDefinition('article.after_price_restore', SettingType::Enum, 'close', SettingChain::Articles, [SettingLevel::Company], 'settings.article.after_price_restore', self::MODULE, choices: ['close', 'reopen']);
        yield new SettingDefinition('article.price_follow_keeps', SettingType::Enum, 'rate', SettingChain::Articles, [SettingLevel::Company], 'settings.article.price_follow_keeps', self::MODULE, choices: ['rate', 'amount']);
    }

    /** What the company's prices keep when moved with their cost; the setting's choices are the enum's, so no other is read. */
    public static function marginKept(ReadSetting $settings, Company $company): MarginKept
    {
        return MarginKept::from($settings->text(new SettingContext($company), self::KEEPS));
    }

    /** The mode a value of the setting says; one it does not know offers, as the default does. */
    public static function modeOf(mixed $chosen): PriceOnCostChange
    {
        return (\is_string($chosen) ? PriceOnCostChange::tryFrom($chosen) : null) ?? PriceOnCostChange::Offer;
    }
}
