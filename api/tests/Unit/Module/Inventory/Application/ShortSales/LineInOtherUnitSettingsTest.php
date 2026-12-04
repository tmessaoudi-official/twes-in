<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Application\ShortSales;

use App\Module\Inventory\Application\ShortSales\LineInOtherUnitSettings;
use App\Settings\Domain\ValueObject\SettingLevel;
use PHPUnit\Framework\TestCase;

final class LineInOtherUnitSettingsTest extends TestCase
{
    public function testALineInAnotherUnitIsSaidUnlessTheCompanyRefusesIt(): void
    {
        $definitions = [...new LineInOtherUnitSettings()->settings()];

        self::assertCount(1, $definitions);
        self::assertSame(LineInOtherUnitSettings::KEY, $definitions[0]->key);
        self::assertSame([LineInOtherUnitSettings::SAY, LineInOtherUnitSettings::REFUSE], $definitions[0]->choices, 'the label gate reads them from the source, so they are written out and this keeps them equal');
        self::assertSame(LineInOtherUnitSettings::SAY, $definitions[0]->default, 'a sale went through and the line left out was said, as it always did');
        self::assertSame([SettingLevel::Company], $definitions[0]->overridableAt);
    }
}
