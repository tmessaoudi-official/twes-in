<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Expenses\Application;

use App\Module\Expenses\Application\ExpenseSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use PHPUnit\Framework\TestCase;

final class ExpenseSettingsTest extends TestCase
{
    public function testTheCompanySaysHowManyDaysPastItsDueDayAnExpenseToPayReadsLateNoneByDefault(): void
    {
        $definitions = [...new ExpenseSettings()->settings()];

        self::assertCount(1, $definitions);
        $grace = $definitions[0];
        self::assertSame(ExpenseSettings::LATE_GRACE_DAYS, $grace->key);
        self::assertSame([SettingType::Int, 0, 0, 90], [$grace->type, $grace->default, $grace->min, $grace->max], 'whole days; 0 reads late the day after the due one');
        self::assertSame([SettingChain::Parties, [SettingLevel::Company], 'expenses'], [$grace->chain, $grace->overridableAt, $grace->module]);
    }
}
