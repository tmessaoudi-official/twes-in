<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Infrastructure\Doctrine\InvoiceRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What an issued invoice is and what an open one is are written once, in `InvoiceRules`, which every statement reading
 * them concatenates. Three copies of « open » once disagreed: the home counted an invoice issued with nothing to pay
 * as late while the aged balance and the late invoices' watch did not. This test refuses a copy written by hand: the
 * amount due compared, a list of statuses in whatever order and length, or a filter of the invoices list naming them.
 * Code holding an invoice asks its status, `InvoiceStatus::isIssued`, which the lists here are held to.
 */
final class InvoiceRulesTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src';

    private const string HOME = 'Module/Invoices/Infrastructure/Doctrine/InvoiceRules.php';

    private const string BY_HAND = '/amount_?due\s+(IS\s+NOT\s+NULL|>\s*0)'
        .'|\[\s*InvoiceStatus::\w+(->value)?,\s*InvoiceStatus::'
        .'|InvoiceStatus::(Draft|Cancelled)\s*!==[^;]*&&\s*InvoiceStatus::(Draft|Cancelled)\s*!=='
        .'|[\'"]issued,\s*partially_paid/i';

    public function testOnlyTheRulesHomeWritesThemInSql(): void
    {
        $uses = 0;
        $byHand = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $path = substr($file->getPathname(), \strlen(self::SRC) + 1);
            $code = (string) file_get_contents($file->getPathname());
            $uses += substr_count($code, 'InvoiceRules::');
            if (self::HOME === $path || str_starts_with($path, 'DataFixtures/Scale/')) {
                continue;
            }
            if (1 === preg_match(self::BY_HAND, $code)) {
                $byHand[] = $path;
            }
        }

        self::assertGreaterThanOrEqual(20, $uses, 'the statements reading the rules were found: a wrong directory finds none and passes');
        self::assertSame([], $byHand, 'these statements write what issued or open means by hand: read it through InvoiceRules, or ask the status');
    }

    public function testTheStatusesAStatementBindsAreTheOnesAnInvoiceIsIssuedIn(): void
    {
        $issued = array_filter(InvoiceStatus::cases(), static fn (InvoiceStatus $status): bool => $status->isIssued());
        $unissued = array_filter(InvoiceStatus::cases(), static fn (InvoiceStatus $status): bool => !$status->isIssued());

        self::assertSame(['issued', 'partially_paid', 'paid'], InvoiceRules::ISSUED_STATUSES);
        self::assertSame(array_column($issued, 'value'), InvoiceRules::ISSUED_STATUSES);
        self::assertSame(array_column($unissued, 'value'), InvoiceRules::UNISSUED_STATUSES);
        self::assertSame([], array_diff(InvoiceRules::OPEN_STATUSES, InvoiceRules::ISSUED_STATUSES), 'what is open was issued');
    }

    /** @return iterable<string, array{string}> */
    public static function copies(): iterable
    {
        yield 'the open statuses' => ["['open' => [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value]]"];
        yield 'the issued ones' => ['[InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value, InvoiceStatus::Paid->value]'];
        yield 'the others, excluded' => ["setParameter('none', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])"];
        yield 'an invoice\'s status among them' => ['in_array($invoice->getStatus(), [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid], true)'];
        yield 'neither of the others' => ['InvoiceStatus::Draft !== $invoice->getStatus() && InvoiceStatus::Cancelled !== $invoice->getStatus()'];
        yield 'the list\'s own filter' => ["'status' => 'issued,partially_paid',"];
        yield 'the amount due' => ['i.amount_due IS NOT NULL'];
    }

    #[DataProvider('copies')]
    public function testACopyIsSeenHoweverItIsWritten(string $code): void
    {
        self::assertMatchesRegularExpression(self::BY_HAND, $code);
    }
}
