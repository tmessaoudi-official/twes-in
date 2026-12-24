<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Realtime;

use App\Module\Reports\Application\DeclaresReport;
use PHPUnit\Framework\TestCase;

/**
 * A report open on a screen is read again on the kinds the web lists as `REPORT_KINDS`: every record a report's own
 * query reads is one of them, or a family renamed elsewhere stays under its former name, and a total moved stays wrong,
 * until the page is reloaded.
 */
final class ReportKindsTest extends TestCase
{
    /** The tables whose changes are said under another kind than their own name. */
    private const array SAID_AS = [
        'invoice_line' => 'invoice',
        'invoice_line_tax' => 'invoice',
        'customer_credit_entry' => 'customer',
        'stock_lot' => 'stock',
        'stock_movement' => 'stock',
    ];

    /** Read by a report, and no kind of its own to hear. */
    private const array NOT_HEARD = [
        'audit_log' => 'every change writes to it: a report hearing it would be read again on each one',
        'path' => 'no table: the family tree a statement builds from product_category',
    ];

    public function testAnOpenReportHearsEveryRecordItReads(): void
    {
        $root = \dirname(__DIR__, 4);
        $heard = [...$this->listed($root.'/web/src/app/reports/report-page.ts', '/REPORT_KINDS = \[(.*?)\] as const/s'), ...$this->listed($root.'/web/src/app/shared/session/session-kinds.ts', '/SESSION_KINDS: readonly string\[\] = \[(.*?)\];/s')];
        $reports = 0;
        $read = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/api/src/Module', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^final (?:readonly )?class \w+ .*\bDeclaresReport\b/m', $source)) {
                continue;
            }
            ++$reports;
            preg_match_all('/\b(?:FROM|JOIN)\s+([a-z_]+)|KeptRecords::join\(\'([a-z_]+)\'|KeptRecords::among\(\'[a-z_.]+\', \'([a-z_]+)\'/', $source, $found, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
            foreach ($found as $match) {
                $table = $match[1] ?? $match[2] ?? $match[3] ?? '';
                $read[$table][] = $file->getBasename('.php');
            }
        }

        self::assertTrue(interface_exists(DeclaresReport::class));
        self::assertGreaterThanOrEqual(13, $reports, 'the reports are read');
        self::assertGreaterThanOrEqual(15, \count($read), 'the tables they name are read');
        $unheard = [];
        foreach ($read as $table => $by) {
            $kind = self::SAID_AS[$table] ?? $table;
            if (!isset(self::NOT_HEARD[$table]) && !\in_array($kind, $heard, true)) {
                $unheard[$kind] = implode(', ', array_unique($by));
            }
        }
        self::assertSame([], $unheard, 'each kind is listed in REPORT_KINDS (web/src/app/reports/report-page.ts)');
        foreach ([...array_keys(self::SAID_AS), ...array_keys(self::NOT_HEARD)] as $table) {
            self::assertArrayHasKey($table, $read, "no report reads $table any more: take it off the list");
        }
    }

    /** @return list<string> */
    private function listed(string $file, string $pattern): array
    {
        if (1 !== preg_match($pattern, (string) file_get_contents($file), $list)) {
            self::fail('no list of kinds is found in '.$file);
        }
        preg_match_all("/'([a-z_]+)'/", $list[1], $kinds);

        return $kinds[1];
    }
}
