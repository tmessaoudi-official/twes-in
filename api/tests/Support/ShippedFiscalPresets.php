<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Fiscal\Application\Basis\TaxBases;
use App\Fiscal\Application\Basis\TaxBasisSettings;
use App\Fiscal\Application\Corrections\StampOnCorrections;
use App\Fiscal\Application\Corrections\StampOnCorrectionSettings;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Rounding\VatRoundingPoints;
use App\Fiscal\Application\Rounding\VatRoundingSettings;
use App\Fiscal\Infrastructure\Currency\IntlCurrencyScales;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use App\Fiscal\Infrastructure\Settings\PresetCountrySettingDefaults;
use App\Fiscal\Infrastructure\Settings\RememberedFiscalChoices;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;

/** The presets and currency scales the application really ships, for use-case tests that should not invent a country. */
final class ShippedFiscalPresets
{
    public static function presets(): YamlFiscalPresets
    {
        return new YamlFiscalPresets(\dirname(__DIR__, 2).'/config/fiscal', ShippedLanguages::catalogue());
    }

    public static function scales(): CurrencyScales
    {
        return new IntlCurrencyScales();
    }

    /** Where VAT is rounded as nobody chose otherwise: each company at its preset's point. */
    public static function vatRoundingPoints(): VatRoundingPoints
    {
        return new VatRoundingPoints(self::choices(self::presets()));
    }

    /** What a credit note does with its invoice's stamp as nobody chose otherwise: each company's preset rule, of the presets given. */
    public static function stampOnCorrections(?YamlFiscalPresets $presets = null): StampOnCorrections
    {
        return new StampOnCorrections(self::choices($presets ?? self::presets()));
    }

    /** Whether each company's prices are typed net or tax included as nobody chose otherwise: its preset's basis, of the presets given. */
    public static function taxBases(?YamlFiscalPresets $presets = null): TaxBases
    {
        return new TaxBases(self::choices($presets ?? self::presets()));
    }

    private static function choices(YamlFiscalPresets $presets): RememberedFiscalChoices
    {
        return new RememberedFiscalChoices(new ReadSetting(new ResolveSettings(new SettingCatalog([new VatRoundingSettings(), new StampOnCorrectionSettings(), new TaxBasisSettings()]), new InMemorySettings(), new PresetCountrySettingDefaults($presets))));
    }
}
