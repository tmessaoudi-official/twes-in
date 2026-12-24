<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Among the documents of one day, the number says which came first, and read as text 10 comes before 9 wherever a
 * company's counter is not padded or has just grown a digit. A statement ordering documents by their number orders them
 * by its length first. The data checks list what is wrong, in no order anyone reads.
 */
final class DocumentNumberOrderTest extends TestCase
{
    private const string SRC = __DIR__.'/../../src/';

    private const array DOCUMENTS = ['Module/Invoices', 'Module/DeliveryNotes', 'Module/Quotes', 'Module/Purchases', 'Module/Expenses'];

    public function testAStatementOrderingDocumentsByNumberReadsTheShorterFirst(): void
    {
        $byLength = 0;
        $asText = [];
        foreach (self::DOCUMENTS as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC.$folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension() || str_contains($file->getPathname(), '/DataHealth/')) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                // Each ORDER BY of a SQL text, to the end of its line, and each query builder's chain of keys.
                preg_match_all('/ORDER BY[^\n]*[\s.]number\b|(?:->(?:orderBy|addOrderBy)\((?:[^()]|\([^()]*\))*\)\s*)+/', $code, $orders);
                foreach ($orders[0] as $order) {
                    if (1 === preg_match('/LENGTH\((\w+\.)?number\)|numberLength/', $order)) {
                        ++$byLength;
                    } elseif (1 === preg_match('/ORDER BY|\'\w+\.number\'/', $order)) {
                        $asText[] = substr($file->getPathname(), \strlen(self::SRC)).': '.trim($order);
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(13, $byLength, 'the orders were found: a pattern finding none passes');
        self::assertSame([], $asText, 'these read 10 before 9: order by LENGTH(number), then by number');
    }

    public function testAListSortedByADocumentsNumberReadsTheShorterFirst(): void
    {
        $lists = 0;
        $asText = [];
        foreach (self::DOCUMENTS as $folder) {
            foreach (glob(self::SRC.$folder.'/Infrastructure/Doctrine/*.php') ?: [] as $file) {
                $code = (string) file_get_contents($file);
                if (!str_contains($code, 'ListOrder::apply(') || 1 !== preg_match('/\'number\' => \'\w+\.number\'/', $code)) {
                    continue;
                }
                ++$lists;
                if (1 !== preg_match('/ListOrder::apply\([^;]*\bnumbers: \[\'number\'\]/', $code)) {
                    $asText[] = substr($file, \strlen(self::SRC));
                }
            }
        }

        self::assertGreaterThanOrEqual(4, $lists, 'the lists were found: a pattern finding none passes');
        self::assertSame([], $asText, 'these read 10 before 9: hand ListOrder the key among its numbers');
    }
}
