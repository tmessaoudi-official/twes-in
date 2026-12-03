<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Rounding;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Settings\Application\Rules\GovernsSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Domain\ValueObject\Refusal;

/**
 * A company chooses where its VAT is rounded only among the points its country's preset allows: France's lists once per
 * rate alone, as the e-invoicing formats it follows refuse a total rounded line by line (BR-CO-17). Nothing follows a
 * change but the documents drafted afterwards, which read it as they are computed.
 */
final readonly class VatRoundingPointAllowed implements GovernsSetting
{
    public const string NOT_IN_PRESET = 'vat_rounding_point_not_in_preset';

    public function __construct(private FiscalPresets $presets)
    {
    }

    public function key(): string
    {
        return VatRoundingSettings::POINT;
    }

    public function refusal(mixed $value, SettingContext $context): ?Refusal
    {
        $point = \is_string($value) ? RoundingPoint::tryFrom($value) : null;
        if (null === $point || null === $context->company) {
            return null;
        }
        $country = $context->company->getFiscalPreset();

        return \in_array($point, $this->presets->get($country)->vatRoundingPoints, true) ? null : self::notInPreset($country);
    }

    public function refusals(): array
    {
        return [self::notInPreset('FR')];
    }

    public function changed(mixed $value): void
    {
    }

    private static function notInPreset(string $country): Refusal
    {
        return new Refusal(self::NOT_IN_PRESET, \sprintf('the %s preset does not allow this VAT rounding point', $country));
    }
}
