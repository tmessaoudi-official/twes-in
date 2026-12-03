<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Whether the accountant's files carry each tax's account beside its code: off, as by default, the files keep their
 * columns, which an accountant's import may read by place; « columns » adds the account the tax is posted to, the
 * sales one in the sales journal, the purchases one in the purchases journal, both in the VAT summary. The accounts are
 * the company's, kept on each tax: no chart of accounts is assumed and none is shipped. Declared after the report
 * files' headings, so the settings page draws it on a row of its own.
 */
#[AsTaggedItem(priority: -221)]
final readonly class AccountingExportSettings implements DeclaresSettings
{
    public const string ACCOUNT_CODES = 'accounting_export.account_codes';
    public const string COLUMNS = 'columns';
    /** The module's key, as AccountingExportModule declares it. */
    private const string MODULE = 'accounting_export';

    public function settings(): iterable
    {
        // The key and its choices written out, as the setting-labels gate reads them.
        yield new SettingDefinition('accounting_export.account_codes', SettingType::Enum, 'off', SettingChain::Parties, [SettingLevel::Company], 'settings.accounting_export.account_codes', self::MODULE, choices: ['off', 'columns']);
    }

    /** Whether the company's accounting files carry each tax's account. */
    public static function withAccounts(ReadSetting $settings, Company $company): bool
    {
        return self::COLUMNS === $settings->text(new SettingContext($company), self::ACCOUNT_CODES);
    }
}
