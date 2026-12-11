<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\ImportExport\Application\Export\ExportForTheBooks;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportsAPeriod;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\AccountingExport\Application\PurchaseEntries;
use App\Module\AccountingExport\Application\SalesDocuments;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportModule;
use App\Module\AccountingExport\Infrastructure\Module\AccountingExportPermission;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The VAT summary of a period: per tax on a rate, the base and the tax of the sales journal and of the purchases
 * journal, added up. It adds what the journals hold and says nothing of what is due, which is the accountant's to
 * declare: fixed charges, which have no base, are left to the sales journal. Where the company asks
 * (accounting_export.account_codes), each row ends with its tax's sales and purchases accounts.
 */
final readonly class VatSummaryExport implements ExportForTheBooks, ExportsAPeriod, WritesAmounts
{
    /** @param int $longestDays the most days one file covers (app.accounting_export.longest_days) */
    public function __construct(
        private SalesDocuments $sales,
        private PurchaseEntries $purchases,
        private CurrencyScales $scales,
        private TaxAccounts $accounts,
        #[Autowire(param: JournalPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function key(): string
    {
        return 'vat-summary';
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
        $columns = ['tax_code', 'tax_rate', 'sales_base', 'sales_tax', 'purchases_base', 'purchases_tax'];

        return $this->accounts->asked($company) ? [...$columns, 'sales_account', 'purchases_account'] : $columns;
    }

    public function amountColumns(): array
    {
        return ['sales_base', 'sales_tax', 'purchases_base', 'purchases_tax'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $period = PeriodAsked::of($query, $this->longestDays);
        $zero = Decimal::zero();
        /** @var array<string, array{0: string, 1: string, 2: \BcMath\Number, 3: \BcMath\Number, 4: \BcMath\Number, 5: \BcMath\Number}> $sums */
        $sums = [];
        foreach ($this->sales->issuedIn($company, $period) as $document) {
            foreach ($document->taxes as $tax) {
                if (null === $tax->rate || null === $tax->base) {
                    continue;
                }
                $key = $tax->code.'|'.$tax->rate;
                $sums[$key] ??= [$tax->code, $tax->rate, $zero, $zero, $zero, $zero];
                $sums[$key][2] = $sums[$key][2]->add(Decimal::of($tax->base));
                $sums[$key][3] = $sums[$key][3]->add(Decimal::of($tax->amount));
            }
        }
        foreach ($this->purchases->enteredIn($company, $period) as $entry) {
            foreach ($entry->taxes as $tax) {
                if (null === $tax->rate || null === $tax->base) {
                    continue;
                }
                $key = $tax->code.'|'.$tax->rate;
                $sums[$key] ??= [$tax->code, $tax->rate, $zero, $zero, $zero, $zero];
                $sums[$key][4] = $sums[$key][4]->add(Decimal::of($tax->base));
                $sums[$key][5] = $sums[$key][5]->add(Decimal::of($tax->amount));
            }
        }
        ksort($sums);
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        $accounts = $this->accounts->of($company);
        foreach ($sums as [$code, $rate, $salesBase, $salesTax, $purchasesBase, $purchasesTax]) {
            // The sums of what was stored, written as each figure is: at the currency's decimals, never rounded.
            $figures = [$code, $rate, $amounts->written((string) $salesBase), $amounts->written((string) $salesTax), $amounts->written((string) $purchasesBase), $amounts->written((string) $purchasesTax)];
            yield null === $accounts ? $figures : [...$figures, $accounts[$code]['sales'] ?? '', $accounts[$code]['purchases'] ?? ''];
        }
    }

    public function period(ExportQuery $query): FilePeriod
    {
        return PeriodAsked::file($query, $this->longestDays);
    }
}
