<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Purchases\Application;

use App\Module\Purchases\Application\Receivers\PurchaseReceiptSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Shared\Domain\ValueObject\ReceiverRule;
use PHPUnit\Framework\TestCase;

final class PurchaseReceiptSettingsTest extends TestCase
{
    public function testTheCompanyAloneSaysWhetherAReceiptNamesWhoReceivedOptionalByDefault(): void
    {
        $definitions = [...new PurchaseReceiptSettings()->settings()];

        self::assertCount(3, $definitions);
        self::assertSame(PurchaseReceiptSettings::RECEIVER, $definitions[0]->key);
        self::assertSame(\array_map(static fn (ReceiverRule $rule): string => $rule->value, ReceiverRule::cases()), $definitions[0]->choices, 'the label gate reads them from the source, so they are written out and this keeps them equal');
        self::assertSame(ReceiverRule::Optional->value, $definitions[0]->default);
        self::assertSame([SettingChain::Parties, [SettingLevel::Company], 'purchases'], [$definitions[0]->chain, $definitions[0]->overridableAt, $definitions[0]->module]);
    }

    public function testTheCompanySaysHowFarAboveWhatWasOrderedAReceiptMayGoNothingByDefault(): void
    {
        $tolerance = [...new PurchaseReceiptSettings()->settings()][1];

        self::assertSame(PurchaseReceiptSettings::OVER_RECEIPT_TOLERANCE, $tolerance->key, 'the label gate reads the key from the source, so it is written out and this keeps it equal');
        self::assertSame([SettingType::Int, 0, 0, 100], [$tolerance->type, $tolerance->default, $tolerance->min, $tolerance->max], 'a whole percent; 0 refuses any excess, as before the setting');
        self::assertSame([SettingChain::Parties, [SettingLevel::Company], 'purchases'], [$tolerance->chain, $tolerance->overridableAt, $tolerance->module]);
    }

    public function testTheCompanySaysHowManyDaysPastItsExpectedDayAnOrderReadsLateNoneByDefault(): void
    {
        $grace = [...new PurchaseReceiptSettings()->settings()][2];

        self::assertSame(PurchaseReceiptSettings::LATE_GRACE_DAYS, $grace->key);
        self::assertSame([SettingType::Int, 0, 0, 90], [$grace->type, $grace->default, $grace->min, $grace->max], 'whole days; 0 reads late the day after the expected one');
        self::assertSame([SettingChain::Parties, [SettingLevel::Company], 'purchases'], [$grace->chain, $grace->overridableAt, $grace->module]);
    }
}
