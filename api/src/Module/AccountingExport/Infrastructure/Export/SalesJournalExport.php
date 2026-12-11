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
use App\Module\AccountingExport\Application\SalesDocuments;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportModule;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportPermission;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The sales journal of a period: one row per tax each issued invoice and credit note carries, its base and amount, with
 * the document's net and total repeated on each, a credit note negative. A document with no tax is one row with none.
 * Days go out as 2026-09-15 and amounts as decimals, so an accountant's software reads them without guessing a locale.
 * Where the company asks (accounting_export.account_codes), each row ends with the sales account of its tax.
 */
final readonly class SalesJournalExport implements ExportForTheBooks, ExportsAPeriod, WritesAmounts
{
    /** @param int $longestDays the most days one file covers (app.accounting_export.longest_days) */
    public function __construct(
        private SalesDocuments $documents,
        private TaxAccounts $accounts,
        private CurrencyScales $scales,
        #[Autowire(param: JournalPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function key(): string
    {
        return 'sales-journal';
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
        $columns = ['date', 'number', 'type', 'customer_number', 'customer', 'customer_identifiers', 'tax_code', 'tax_rate', 'base', 'tax', 'document_net', 'document_total', 'currency'];

        return $this->accounts->asked($company) ? [...$columns, 'account'] : $columns;
    }

    public function amountColumns(): array
    {
        return ['base', 'tax', 'document_net', 'document_total'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        $accounts = $this->accounts->of($company);
        $account = static fn (string $code): array => null === $accounts ? [] : [$accounts[$code]['sales'] ?? ''];
        foreach ($this->documents->issuedIn($company, PeriodAsked::of($query, $this->longestDays)) as $document) {
            $head = [$document->issueDate->format('Y-m-d'), $document->number, $document->type, $document->customerNumber, $document->customerName, $document->customerIdentifiers];
            $tail = [$amounts->written($document->totalNet), $amounts->written($document->total), $company->getCurrency()];
            if ([] === $document->taxes) {
                yield [...$head, '', '', $amounts->written($document->totalNet), $amounts->zero(), ...$tail, ...$account('')];
                continue;
            }
            foreach ($document->taxes as $tax) {
                yield [...$head, $tax->code, $tax->rate ?? '', $amounts->written($tax->base), $amounts->written($tax->amount), ...$tail, ...$account($tax->code)];
            }
        }
    }

    public function period(ExportQuery $query): FilePeriod
    {
        return PeriodAsked::file($query, $this->longestDays);
    }
}
