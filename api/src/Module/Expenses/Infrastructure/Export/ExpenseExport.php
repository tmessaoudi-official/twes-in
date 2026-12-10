<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Export;

use App\Fiscal\Application\CurrencyScales;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Module\Expenses\Infrastructure\ApiPlatform\Payload\ExpenseSearchReader;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\Expenses\Infrastructure\Module\ExpensesModule;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;

/**
 * The expenses list as a file (docs/SPEC.md § 7, row 60): one row per expense, under the search, status, vendor,
 * category and order the screen shows. Days go out as 2026-09-15 and amounts at the currency's scale, as the list
 * shows them, so a spreadsheet sums and sorts them without guessing a locale. `amount_to_pay` is what the supplier is
 * handed, the gross less what was withheld, so it is the same on a draft as on a paid expense: whether it was paid is
 * `status` and `paid_on`.
 */
final readonly class ExpenseExport implements WritesAmounts
{
    private const int BATCH = 200;

    public function __construct(private ManageExpenses $manage, private CurrencyScales $scales)
    {
    }

    public function key(): string
    {
        return 'expenses';
    }

    public function permission(): string
    {
        return ExpensePermission::READ;
    }

    public function module(): string
    {
        return ExpensesModule::KEY;
    }

    public function columns(Company $company): array
    {
        return ['date', 'reference', 'description', 'vendor', 'category', 'currency', 'amount_net', 'tax_amount', 'fixed_amount', 'amount_gross', 'withholding_amount', 'amount_to_pay', 'status', 'due_date', 'paid_on', 'payment_method', 'notes'];
    }

    public function amountColumns(): array
    {
        return ['amount_net', 'tax_amount', 'fixed_amount', 'amount_gross', 'withholding_amount', 'amount_to_pay'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        // The file names each vendor, and sorts by it, as the list does.
        $recorded = $this->manage->namesVendorAsRecorded($company);
        $search = ExpenseSearchReader::read($query->parameters(), $query->text(), $query->order(ExpenseSearch::SORTS))->withVendorAsRecorded($recorded);
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));

        for ($page = 1;; ++$page) {
            $answer = $this->manage->search($company, $search, new PageRequest($page, self::BATCH));
            foreach ($answer->items as $expense) {
                yield self::row($expense, $amounts, $recorded);
            }
            if ($page * self::BATCH >= $answer->total || [] === $answer->items) {
                return;
            }
        }
    }

    /** @return list<string> */
    private static function row(Expense $expense, FileAmounts $amounts, bool $vendorAsRecorded): array
    {
        return [
            $expense->getDate()->format('Y-m-d'),
            $expense->getReference() ?? '',
            $expense->getDescription(),
            ($vendorAsRecorded ? $expense->getVendor() : $expense->getVendor()?->standingFor())?->getProfile()->name ?? $expense->getPayee() ?? '',
            $expense->getCategory()?->getName() ?? '',
            $expense->getCurrency(),
            $amounts->written($expense->getAmountNet()),
            $amounts->written($expense->getTaxAmount()),
            $amounts->written($expense->getFixedAmount()),
            $amounts->written($expense->getAmountGross()),
            $amounts->written($expense->getWithholdingAmount()),
            $amounts->written($expense->getAmountPaid()),
            $expense->getStatus()->value,
            $expense->getDueDate()?->format('Y-m-d') ?? '',
            $expense->getPaidOn()?->format('Y-m-d') ?? '',
            $expense->getPaymentMethod()->value ?? '',
            $expense->getNotes() ?? '',
        ];
    }
}
