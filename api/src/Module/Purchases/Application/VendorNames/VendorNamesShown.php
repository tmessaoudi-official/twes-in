<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Application\VendorNames;

use App\Module\Purchases\Application\OrderVendors;
use App\Module\Vendors\Application\VendorNameSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The vendor name an order goes by on the company's screens, one answer for the list, its sort and « À surveiller »: the
 * vendor standing for the one it names now, the vendor kept when it was merged away, by its name today; or, where the
 * company names the vendor recorded, the name the order itself saved. A sent order's printed vendor stays in its
 * snapshot either way.
 */
final readonly class VendorNamesShown
{
    public function __construct(private OrderVendors $vendors, private ReadSetting $settings)
    {
    }

    /**
     * The name shown for each of these vendors, keyed by the id asked; null when the company names the vendor recorded,
     * each order then showing the name it saved.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, string>|null
     */
    public function of(Company $company, array $ids): ?array
    {
        if (VendorNameSettings::RECORDED === $this->settings->value(new SettingContext($company), VendorNameSettings::MERGED_NAMES)) {
            return null;
        }
        $names = [];
        foreach ([] === $ids ? [] : $this->vendors->standingFor($company, $ids) as $id => $vendor) {
            $names[$id] = $vendor->name;
        }

        return $names;
    }

    /**
     * The vendors whose orders show a name holding the words: each vendor so named and every vendor merged into it, whose
     * orders show the vendor kept; null when the company names the vendor recorded, each order then found by the name it
     * saved alone.
     *
     * @return list<Uuid>|null
     */
    public function named(Company $company, string $words): ?array
    {
        if (VendorNameSettings::RECORDED === $this->settings->value(new SettingContext($company), VendorNameSettings::MERGED_NAMES)) {
            return null;
        }
        $named = $this->vendors->named($company, $words);

        return [] === $named ? [] : $this->vendors->withMergedAway($company, $named);
    }
}
