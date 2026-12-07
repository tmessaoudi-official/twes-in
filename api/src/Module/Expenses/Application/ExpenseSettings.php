<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;

/**
 * The expenses module's settings: how many days past its due day an expense still to pay waits before it reads « En
 * retard », none by default, so a shop paying its vendors on a weekly round is not told late every week.
 */
final readonly class ExpenseSettings implements DeclaresSettings
{
    public const string LATE_GRACE_DAYS = 'expense.late_grace_days';
    /** The module's key, as ExpensesModule declares it. */
    private const string MODULE = 'expenses';

    public function settings(): iterable
    {
        yield new SettingDefinition(self::LATE_GRACE_DAYS, SettingType::Int, 0, SettingChain::Parties, [SettingLevel::Company], 'settings.expense.late_grace_days', self::MODULE, min: 0, max: 90);
    }

    /**
     * The first due day that is not late on the company's day `$today`, YYYY-MM-DD: an expense due before it, its grace
     * spent, is late.
     */
    public static function lateBefore(ReadSetting $settings, Company $company, \DateTimeImmutable $today): string
    {
        return $today->modify(\sprintf('-%d days', $settings->integer(new SettingContext($company), self::LATE_GRACE_DAYS)))->format('Y-m-d');
    }
}
