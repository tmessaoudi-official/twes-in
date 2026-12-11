<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\Fiscal\Application\CurrencyScales;
use App\ImportExport\Application\Export\ExportForTheBooks;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportsAPeriod;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\AccountingExport\Application\PurchaseEntries;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportModule;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportPermission;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The purchases journal of a period: one row per tax each expense entered in the books carries, its base and amount
 * beside the expense's net and gross, on its own day; a draft is not in them. Where the company asks
 * (accounting_export.account_codes), each row ends with the purchases account of its tax.
 */
final readonly class PurchasesJournalExport implements ExportForTheBooks, ExportsAPeriod, WritesAmounts
{
    /** @param int $longestDays the most days one file covers (app.accounting_export.longest_days) */
    public function __construct(
        private PurchaseEntries $purchases,
        private TaxAccounts $accounts,
        private CurrencyScales $scales,
        #[Autowire(param: JournalPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function key(): string
    {
        return 'purchases-journal';
    }

    public function permission(): string
    {
        return AccountingExportPermission::EXPORT;
    }

    public function module(): string
    {
        return AccountingExportModule::KEY;
    }

    public function columns(Company $company): array
    {
        $columns = ['date', 'reference', 'vendor', 'description', 'category', 'tax_code', 'tax_rate', 'base', 'tax', 'net', 'gross', 'withholding', 'status', 'paid_on', 'payment_method', 'currency'];

        return $this->accounts->asked($company) ? [...$columns, 'account'] : $columns;
    }

    public function amountColumns(): array
    {
        return ['base', 'tax', 'net', 'gross', 'withholding'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        $accounts = $this->accounts->of($company);
        foreach ($this->purchases->enteredIn($company, PeriodAsked::of($query, $this->longestDays)) as $entry) {
            // One row a tax the bill carries, as the sales journal writes a document; a bill with none is one row.
            foreach ([] === $entry->taxes ? [null] : $entry->taxes as $tax) {
                yield [$entry->date->format('Y-m-d'), $entry->reference, $entry->vendor, $entry->description, $entry->category, $tax->code ?? '', $tax->rate ?? '', $amounts->written($tax?->base), null === $tax ? $amounts->zero() : $amounts->written($tax->amount), $amounts->written($entry->net), $amounts->written($entry->gross), $amounts->written($entry->withholding), $entry->status, $entry->paidOn?->format('Y-m-d') ?? '', $entry->paymentMethod, $company->getCurrency(), ...(null === $accounts ? [] : [$accounts[$tax->code ?? '']['purchases'] ?? ''])];
            }
        }
    }

    public function period(ExportQuery $query): FilePeriod
    {
        return PeriodAsked::file($query, $this->longestDays);
    }
}
