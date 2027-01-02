<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Fiscal\Application\Choices\FiscalChoices;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Settings\Application\CountrySettingDefaults;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A company that never chose computes its figures as the release the shop runs since v2026.10.30.1 did. Every choice
 * that moves an amount, a cost or a price and became a setting since that release defaults, in each country, to what
 * that release did with no choice at all: its preset's rounding point and stamp on corrections, and what its code did
 * (each setting's declaration says « as before »). A default changed here changes figures under every company that
 * never chose: it is a release-note line (SettingDefaultsChangedTest) and, for a fiscal answer, the accountant's.
 * The calculator itself is held to the release's arithmetic by docs/spec/pricing-vectors.json (PricingVectorsTest).
 */
final class R32EquivalenceTest extends KernelTestCase
{
    /** What v2026.10.30.1 did, the same in every country, read in its code and its presets. */
    private const array RELEASE = [
        // rounding.vat_point of both presets: once per rate on the lines' summed base.
        'document.vat_rounding_point' => 'per_rate_group',
        // corrections.stamp of both presets: given back once, on the note completing the invoice.
        'credit_note.stamp' => 'given_back_once',
        // A credit note's lines took the product's cost at the note's own issue.
        'credit_note.cost' => 'at_issue',
        // A credit note put nothing back in stock unless asked line by line.
        'credit_note.returned_by_default' => false,
        // A price following its cost kept its margin's rate.
        'article.price_follow_keeps' => 'rate',
        // A line's discount amount was typed for the whole line.
        'document.line_discount_amount_entry' => 'per_line',
        // Two price lists of one kind for one customer: the lower price.
        'price_list.same_kind_tie' => 'lowest',
        // An imported price with more decimals than the currency was refused.
        'import.products_excess_decimals' => 'refuse',
        // Imported stock with no cost took the product's.
        'import.stock_cost_fallback' => 'product',
        // A receipt above what was ordered was refused.
        'purchase_receipt.over_receipt_tolerance_percent' => 0,
    ];

    /** What v2026.10.30.1's presets gave each country under `settings:`. */
    private const array RELEASE_BY_COUNTRY = [
        'TN' => ['document.amount_in_words' => true],
        'FR' => ['document.amount_in_words' => false],
    ];

    /** A company of each preset: its currency and its time zone. */
    private const array COMPANIES = [
        'TN' => ['TND', 'Africa/Tunis'],
        'FR' => ['EUR', 'Europe/Paris'],
    ];

    public function testEveryMoneyChoiceDefaultsToWhatTheReleaseDidInEachCountry(): void
    {
        self::bootKernel();
        $catalog = static::getContainer()->get(SettingCatalog::class);
        $countries = static::getContainer()->get(CountrySettingDefaults::class);

        foreach (self::RELEASE_BY_COUNTRY as $country => $own) {
            $byCountry = $countries->of($country);
            foreach ([...self::RELEASE, ...$own] as $key => $released) {
                $definition = $catalog->definitionOf($key);
                self::assertNotNull($definition, $key.' is still a setting');
                $default = \array_key_exists($key, $byCountry) ? $byCountry[$key] : $definition->default;
                self::assertSame($released, $default, \sprintf('%s in %s defaults to what v2026.10.30.1 did', $key, $country));
            }
        }
    }

    /**
     * The same answers through what the calculator is handed: the settings a company never touched, read as every use
     * case reads them, and the fiscal choices its documents are computed under.
     */
    public function testACompanyThatNeverChoseIsHandedWhatTheReleaseDid(): void
    {
        self::bootKernel();
        $settings = static::getContainer()->get(ReadSetting::class);
        $choices = static::getContainer()->get(FiscalChoices::class);

        foreach (self::COMPANIES as $country => [$currency, $zone]) {
            $company = new Company('Never chose', $country, $currency, 'fr', $zone, new \DateTimeImmutable('2026-12-06 10:00:00'));
            $context = new SettingContext($company);
            foreach ([...self::RELEASE, ...self::RELEASE_BY_COUNTRY[$country]] as $key => $released) {
                self::assertSame($released, $settings->value($context, $key), \sprintf('%s read for a company in %s', $key, $country));
            }
            self::assertSame(RoundingPoint::from(self::RELEASE['document.vat_rounding_point']), $choices->vatRoundingPoint($company), $country);
            self::assertSame(StampOnCorrection::from(self::RELEASE['credit_note.stamp']), $choices->stampOnCorrection($company), $country);
        }
    }

    /** A preset added since names its own release figures before a company there is told it computes as before. */
    public function testEveryPresetIsHeldHere(): void
    {
        $presets = glob(__DIR__.'/../../config/fiscal/*.yaml');
        self::assertNotFalse($presets);
        $countries = \array_map(static fn (string $preset): string => basename($preset, '.yaml'), $presets);
        sort($countries);
        $held = array_keys(self::RELEASE_BY_COUNTRY);
        sort($held);

        self::assertSame($held, $countries);
    }
}
