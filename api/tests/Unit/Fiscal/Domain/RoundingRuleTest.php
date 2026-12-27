<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Domain;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\RoundingRule;
use App\Tests\Support\ShippedFiscalPresets;
use BcMath\Number;
use PHPUnit\Framework\TestCase;

/** A rounding rule a preset may name is one the figures are really computed with. */
final class RoundingRuleTest extends TestCase
{
    public function testEveryRuleAPresetMayNameIsTheOneDocumentsAreComputedWith(): void
    {
        foreach (RoundingRule::cases() as $rule) {
            foreach (['0.0005', '-0.0005', '0.0015', '-0.0015', '0.0025', '0.0004', '-0.0006'] as $tie) {
                self::assertSame((string) new Number($tie)->round(3, $rule->mode()), (string) Decimal::round(new Number($tie), 3), $rule->value.' of '.$tie);
            }
        }
        $presets = ShippedFiscalPresets::presets();
        foreach ($presets->keys() as $country) {
            self::assertSame(RoundingRule::HalfUp, $presets->get($country)->roundingRule, $country);
        }
    }
}
