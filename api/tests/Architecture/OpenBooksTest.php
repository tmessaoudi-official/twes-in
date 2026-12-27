<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Inventory\Application\ReceiptCost\CorrectReceiptCost;
use App\Module\Inventory\Infrastructure\Erasure\StockResetErasure;
use App\Module\Invoices\Application\Bulk\CashInvoicesInBulk;
use App\Module\Invoices\Application\Credit\ManageCustomerCredit;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Application\Numbering\AllocateNumber;
use PHPUnit\Framework\TestCase;

/**
 * Whether the books take a day is asked of `OpenBooks` alone, which reads the closing day again and keeps it: judged on
 * the company a request read when it arrived, a write landed in books closed since. Each asker's race is in
 * `ClosedBooksRaceTest`, which takes a new one named here.
 */
final class OpenBooksTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src';

    private const array ASKERS = [ManageExpenses::class, CorrectReceiptCost::class, StockResetErasure::class, CashInvoicesInBulk::class, ManageCustomerCredit::class, ManagePayments::class, AllocateNumber::class];

    public function testOnlyOpenBooksJudgesADayAgainstTheClosingDay(): void
    {
        $judges = [];
        $askers = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $class = 'App\\'.strtr(substr($file->getPathname(), \strlen(self::SRC) + 1, -4), '/', '\\');
            $code = (string) file_get_contents($file->getPathname());
            if (str_contains($code, '->assertOpenOn(')) {
                $judges[] = $class;
            }
            if (str_contains($code, '->books->admit(')) {
                $askers[] = $class;
            }
        }
        sort($askers);

        self::assertSame([OpenBooks::class], $judges, 'ask OpenBooks::admit() inside the write\'s transaction');
        self::assertSame(self::ASKERS, $askers, 'a write that asks is named here and raced in ClosedBooksRaceTest');
    }
}
