<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\Settings;

use App\Fiscal\Application\Basis\TaxBasisSettings;
use App\Fiscal\Application\Corrections\StampOnCorrectionSettings;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Rounding\VatRoundingSettings;
use App\Settings\Application\CountrySettingDefaults;

/**
 * A country's setting defaults are the `settings` its preset file names, and where its VAT is rounded, whether its
 * prices are typed net of tax and what a credit note does with its invoice's stamp, which the preset says beside its
 * other fiscal rules; a country without a preset gives none.
 */
final readonly class PresetCountrySettingDefaults implements CountrySettingDefaults
{
    public function __construct(private FiscalPresets $presets)
    {
    }

    public function of(string $country): array
    {
        if (!$this->presets->has($country)) {
            return [];
        }
        $preset = $this->presets->get($country);

        return [
            VatRoundingSettings::POINT => $preset->vatRoundingPoint->value,
            TaxBasisSettings::BASIS => $preset->taxBasis->value,
            StampOnCorrectionSettings::STAMP => $preset->stampOnCorrection->value,
        ] + $preset->settings;
    }
}
