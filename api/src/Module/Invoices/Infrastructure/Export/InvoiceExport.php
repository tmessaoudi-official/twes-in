<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Export;

use App\Fiscal\Application\CurrencyScales;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\ValueObject\InvoiceKind;
use App\Module\Invoices\Domain\ValueObject\InvoiceSearch;
use App\Module\Invoices\Infrastructure\ApiPlatform\Payload\InvoiceSearchReader;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;

/**
 * The invoices and credit notes list as a file (docs/SPEC.md § 7, row 60): one row per document, under the search,
 * status, kind, customer and order the screen shows; a deposit is named `deposit` in the type column, so the file
 * tells it from a final invoice. Days go out as 2026-09-15, amounts as the decimals the document
 * holds, so a spreadsheet sums and sorts them without guessing a locale.
 */
final readonly class InvoiceExport implements WritesAmounts
{
    private const int BATCH = 200;
    private const string KEY = 'invoices';

    public function __construct(private ManageInvoices $manage, private InvoiceTotals $totals, private ClockInterface $clock, private CurrencyScales $scales)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function permission(): string
    {
        return InvoicePermission::READ;
    }

    public function module(): string
    {
        return InvoicesModule::KEY;
    }

    public function columns(Company $company): array
    {
        return ['number', 'type', 'status', 'customer_number', 'customer', 'issue_date', 'due_date', 'currency', 'total_net', 'total_tax', 'total', 'amount_paid', 'amount_credited', 'amount_due', 'customer_reference'];
    }

    public function amountColumns(): array
    {
        return ['total_net', 'total_tax', 'total', 'amount_paid', 'amount_credited', 'amount_due'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        $search = InvoiceSearchReader::read($query->parameters(), $query->text(), $query->order(InvoiceSearch::SORTS), $company, $this->clock->now());

        for ($page = 1;; ++$page) {
            $answer = $this->manage->search($company, $search, new PageRequest($page, self::BATCH));
            foreach ($answer->items as $invoice) {
                yield $this->row($invoice, $company, $amounts);
            }
            if ($page * self::BATCH >= $answer->total || [] === $answer->items) {
                return;
            }
        }
    }

    /** @return list<string> */
    private function row(Invoice $invoice, Company $company, FileAmounts $amounts): array
    {
        $figures = $this->totals->figures($invoice);
        $snapshot = $invoice->getCustomerSnapshot();
        $customer = $invoice->getCustomer();

        return [
            $invoice->getNumber() ?? '',
            InvoiceKind::of($invoice)->value,
            $invoice->getStatus()->value,
            $snapshot->number ?? $customer->getNumber(),
            $snapshot->name ?? $customer->getProfile()->name,
            $invoice->getIssueDate()?->format('Y-m-d') ?? '',
            $invoice->getDueDate()?->format('Y-m-d') ?? '',
            $company->getCurrency(),
            $amounts->written($figures->totalNet),
            $amounts->written($figures->totalTax),
            $amounts->written($figures->total),
            $amounts->written($figures->amountPaid),
            $amounts->written($figures->amountCredited),
            $amounts->written($figures->amountDue),
            $invoice->getHeader()->customerReference ?? '',
        ];
    }
}
