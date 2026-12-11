<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxUse;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Preset\PresetRegime;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * What a change of regime reaches, both ways. The families the new regime leaves out that the one in force does not: a
 * document carrying one is refused when it is issued, sent or validated, as its save would be, until its taxes are
 * changed. The families it allows that the one in force left out: a document carrying none of them is issued as it
 * stands, without them, unless changed.
 */
final readonly class RegimeChangeUses
{
    public function __construct(private ExcludedTaxFamilies $excluded, private FiscalPresets $presets, private CustomerTaxRegimeRepository $customerRegimes)
    {
    }

    /** The company's VAT regime becoming this one; null when its preset offers companies no regime of that code. */
    public function ofCompanyRegime(Company $company, string $code): ?RegimeChange
    {
        $regime = array_find($this->presets->get($company->getFiscalPreset())->companyVatRegimes, static fn (PresetRegime $regime): bool => $regime->code === $code);
        if (null === $regime) {
            return null;
        }

        return self::change($regime->excludedFamilies, $this->excluded->companyRegime($company)->excludedFamilies ?? [], null);
    }

    /** A customer's regime becoming this one; null when the company's preset offers customers no regime of that code. */
    public function ofCustomerRegime(Company $company, CustomerTaxRegime $current, string $code, Uuid $customerId): ?RegimeChange
    {
        $regime = $this->customerRegimes->ofPresetAndCode($company->getFiscalPreset(), $code);
        if (null === $regime) {
            return null;
        }

        return self::change($this->excluded->of($company, $regime), $this->excluded->of($company, $current), $customerId);
    }

    /**
     * @param list<TaxFamily> $after  the families the new regime leaves out
     * @param list<TaxFamily> $before the families the regime in force leaves out
     */
    private static function change(array $after, array $before, ?Uuid $customerId): RegimeChange
    {
        return new RegimeChange(TaxUses::ofFamilies(self::added($after, $before), $customerId), TaxUses::lackingFamilies(self::added($before, $after), $customerId));
    }

    /**
     * @param list<TaxFamily> $after
     * @param list<TaxFamily> $before
     *
     * @return list<TaxFamily>
     */
    private static function added(array $after, array $before): array
    {
        return array_values(array_filter($after, static fn (TaxFamily $family): bool => !\in_array($family, $before, true)));
    }
}
