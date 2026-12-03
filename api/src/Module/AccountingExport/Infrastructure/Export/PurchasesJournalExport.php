<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\ImportExport\Application\Export\ExportForTheBooks;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\AccountingExport\Application\PurchaseEntries;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportModule;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportPermission;
use App\Tenancy\Domain\Model\Company;

/**
 * The purchases journal of a period: one row per tax each expense entered in the books carries, its base and amount
 * beside the expense's net and gross, on its own day; a draft is not in them. Where the company asks
 * (accounting_export.account_codes), each row ends with the purchases account of its tax.
 */
final readonly class PurchasesJournalExport implements ExportForTheBooks
{
    public function __construct(private PurchaseEntries $purchases, private TaxAccounts $accounts)
    {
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

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $accounts = $this->accounts->of($company);
        foreach ($this->purchases->enteredIn($company, PeriodAsked::of($query)) as $entry) {
            // One row a tax the bill carries, as the sales journal writes a document; a bill with none is one row.
            foreach ([] === $entry->taxes ? [null] : $entry->taxes as $tax) {
                yield [$entry->date->format('Y-m-d'), $entry->reference, $entry->vendor, $entry->description, $entry->category, $tax->code ?? '', $tax->rate ?? '', $tax->base ?? '', $tax->amount ?? '0.000', $entry->net, $entry->gross, $entry->withholding, $entry->status, $entry->paidOn?->format('Y-m-d') ?? '', $entry->paymentMethod, $company->getCurrency(), ...(null === $accounts ? [] : [$accounts[$tax->code ?? '']['purchases'] ?? ''])];
            }
        }
    }
}
