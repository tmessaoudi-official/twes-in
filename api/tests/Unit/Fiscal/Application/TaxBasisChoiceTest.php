<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Application;

use App\Fiscal\Application\Basis\TaxBasisAllowed;
use App\Fiscal\Application\Basis\TaxBasisSettings;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\TaxIncludedPresets;
use PHPUnit\Framework\TestCase;

/**
 * Whether a price is typed net of tax or tax included is the preset's to allow and the company's to choose among what
 * it allows. No source settles it for Tunisia or France, so neither allows more than the net prices they always had.
 */
final class TaxBasisChoiceTest extends TestCase
{
    /**
     * Before a preset allows prices typed tax included, everything reading a document's typed price as a net one has to
     * read its basis: the sale price's checks against the cost, a customer's price history, the price lists and pickers,
     * the web's price field and its label. Adding the value to a preset without them would sell at the wrong price.
     */
    public function testNoShippedPresetAllowsPricesTypedTaxIncluded(): void
    {
        $presets = ShippedFiscalPresets::presets();
        foreach ($presets->keys() as $country) {
            $preset = $presets->get($country);
            self::assertSame([TaxBasis::Exclusive, [TaxBasis::Exclusive]], [$preset->taxBasis, $preset->taxBases], $country);
            self::assertFalse(new TaxBasisAllowed($presets)->offered(self::companyOf($country)), $country.': a choice of one is no choice');
            self::assertSame(TaxBasisAllowed::NOT_IN_PRESET, new TaxBasisAllowed($presets)->refusal('inclusive', self::companyOf($country))?->reason, $country);
            self::assertNull(new TaxBasisAllowed($presets)->refusal('exclusive', self::companyOf($country)), $country);
        }
    }

    public function testAPresetAllowingBothOffersTheChoice(): void
    {
        $copy = new TaxIncludedPresets();
        try {
            $rule = new TaxBasisAllowed($copy->read());
            self::assertTrue($rule->offered(self::companyOf('TN')));
            self::assertNull($rule->refusal('inclusive', self::companyOf('TN')));
        } finally {
            $copy->remove();
        }
    }

    /** What a company's documents are drafted on: its preset's basis until it chooses, then its own. */
    public function testACompanyStartsFromItsPresetsBasis(): void
    {
        $company = self::companyOf('TN')->company ?? throw new \LogicException('a company');
        self::assertSame(TaxBasis::Exclusive, ShippedFiscalPresets::taxBases()->ofCompany($company));

        $copy = new TaxIncludedPresets('inclusive');
        try {
            self::assertSame(TaxBasis::Inclusive, ShippedFiscalPresets::taxBases($copy->read())->ofCompany($company));
        } finally {
            $copy->remove();
        }
    }

    public function testTheChoicesAreTheCalculatorsBases(): void
    {
        $definition = new SettingCatalog([new TaxBasisSettings()])->definitionOf(TaxBasisSettings::BASIS);
        self::assertNotNull($definition);
        self::assertSame(array_column(TaxBasis::cases(), 'value'), $definition->choices);
        self::assertSame(TaxBasis::Exclusive->value, $definition->default, 'a company that never chose types net prices, as before');
    }

    private static function companyOf(string $country): SettingContext
    {
        return new SettingContext(new Company('Acme', $country, 'TN' === $country ? 'TND' : 'EUR', 'fr', 'Africa/Tunis', new \DateTimeImmutable('2026-01-05 10:00:00')));
    }
}
