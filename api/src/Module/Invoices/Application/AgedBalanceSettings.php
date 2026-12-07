<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Where lateness is cut, each a company setting: the last day of each of three brackets of days late, past the last of
 * which an invoice is in the open bracket, for the aged balance and, on bounds of its own, for the home's overdue bar,
 * which kept its 15, 30 and 45 days when it stopped being fixed in code. Both are read through one canon,
 * LatenessBrackets.
 *
 * Declared last of its chain: the defaults page lays its fields two to a row in the order declared, and three fields
 * anywhere else would move every field after them by a cell, out of the rows they share.
 */
#[AsTaggedItem(priority: -100)]
final readonly class AgedBalanceSettings implements DeclaresSettings
{
    public const string FIRST_DAYS = 'aged_balance.first_days';
    public const string SECOND_DAYS = 'aged_balance.second_days';
    public const string THIRD_DAYS = 'aged_balance.third_days';
    public const string HOME_FIRST_DAYS = 'aged_balance.home_first_days';
    public const string HOME_SECOND_DAYS = 'aged_balance.home_second_days';
    public const string HOME_THIRD_DAYS = 'aged_balance.home_third_days';

    /** The module's key, as InvoicesModule declares it. */
    private const string MODULE = 'invoices';

    public function settings(): iterable
    {
        $company = [SettingLevel::Company];
        yield new SettingDefinition(self::FIRST_DAYS, SettingType::Int, 30, SettingChain::Parties, $company, 'settings.aged_balance.first_days', self::MODULE, min: 1, max: 730);
        yield new SettingDefinition(self::SECOND_DAYS, SettingType::Int, 60, SettingChain::Parties, $company, 'settings.aged_balance.second_days', self::MODULE, min: 1, max: 730);
        yield new SettingDefinition(self::THIRD_DAYS, SettingType::Int, 90, SettingChain::Parties, $company, 'settings.aged_balance.third_days', self::MODULE, min: 1, max: 730);
        yield new SettingDefinition(self::HOME_FIRST_DAYS, SettingType::Int, 15, SettingChain::Parties, $company, 'settings.aged_balance.home_first_days', self::MODULE, min: 1, max: 730);
        yield new SettingDefinition(self::HOME_SECOND_DAYS, SettingType::Int, 30, SettingChain::Parties, $company, 'settings.aged_balance.home_second_days', self::MODULE, min: 1, max: 730);
        yield new SettingDefinition(self::HOME_THIRD_DAYS, SettingType::Int, 45, SettingChain::Parties, $company, 'settings.aged_balance.home_third_days', self::MODULE, min: 1, max: 730);
    }

    /** The aged balance's brackets for a company. */
    public static function report(ReadSetting $settings, Company $company): LatenessBrackets
    {
        return self::brackets($settings, $company, [self::FIRST_DAYS, self::SECOND_DAYS, self::THIRD_DAYS]);
    }

    /** The home's overdue bar's brackets for a company. */
    public static function home(ReadSetting $settings, Company $company): LatenessBrackets
    {
        return self::brackets($settings, $company, [self::HOME_FIRST_DAYS, self::HOME_SECOND_DAYS, self::HOME_THIRD_DAYS]);
    }

    /** @param list<string> $keys */
    private static function brackets(ReadSetting $settings, Company $company, array $keys): LatenessBrackets
    {
        $context = new SettingContext($company);

        return LatenessBrackets::of($settings->integers($context, $keys));
    }
}
