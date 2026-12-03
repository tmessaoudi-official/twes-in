<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Module\AccountingExport\Application\AccountingExportSettings;
use App\Settings\Application\ReadSetting;
use App\Tenancy\Domain\Model\Company;

/**
 * The accounts each tax of a company is posted to, by its code, read once for a file, or null where the company did
 * not ask for them (accounting_export.account_codes), so the files keep their columns. A code no tax holds any more
 * reads as no account, an empty cell.
 */
final readonly class TaxAccounts
{
    public function __construct(private TaxComponentRepository $components, private ReadSetting $settings)
    {
    }

    public function asked(Company $company): bool
    {
        return AccountingExportSettings::withAccounts($this->settings, $company);
    }

    /** @return array<string, array{sales: string, purchases: string}>|null by tax code; null where the company did not ask */
    public function of(Company $company): ?array
    {
        if (!$this->asked($company)) {
            return null;
        }
        $accounts = [];
        foreach ($this->components->ofCompany($company->getId()) as $component) {
            $accounts[$component->getCode()] = ['sales' => $component->getSalesAccount() ?? '', 'purchases' => $component->getPurchasesAccount() ?? ''];
        }

        return $accounts;
    }
}
