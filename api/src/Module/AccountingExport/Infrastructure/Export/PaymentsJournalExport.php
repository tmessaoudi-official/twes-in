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
use App\Module\AccountingExport\Application\PaymentEntries;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportModule;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportPermission;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The payments journal of a period: one row per payment received on an invoice, on the day it was received. */
final readonly class PaymentsJournalExport implements ExportForTheBooks, ExportsAPeriod, WritesAmounts
{
    /** @param int $longestDays the most days one file covers (app.accounting_export.longest_days) */
    public function __construct(
        private PaymentEntries $payments,
        private CurrencyScales $scales,
        #[Autowire(param: JournalPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function key(): string
    {
        return 'payments-journal';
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
        return ['date', 'invoice_number', 'customer_number', 'customer', 'method', 'reference', 'amount', 'currency'];
    }

    public function amountColumns(): array
    {
        return ['amount'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        foreach ($this->payments->receivedIn($company, PeriodAsked::of($query, $this->longestDays)) as $payment) {
            yield [$payment->date->format('Y-m-d'), $payment->invoiceNumber, $payment->customerNumber, $payment->customerName, $payment->method, $payment->reference, $amounts->written($payment->amount), $company->getCurrency()];
        }
    }

    public function period(ExportQuery $query): FilePeriod
    {
        return PeriodAsked::file($query, $this->longestDays);
    }
}
