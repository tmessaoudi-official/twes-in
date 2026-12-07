<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Module\DeliveryNotes\Application\DeliveryNotePage;
use App\Module\Invoices\Application\InvoicePage;
use App\Module\Purchases\Application\PurchaseOrderPage;
use App\Module\Quotes\Application\QuotePage;
use PHPUnit\Framework\TestCase;

/**
 * One canon for a document's printed notes: every printed document with a « Remarques » block prints its own remarks
 * and, under them, the company's `document.printed_notes`, which its page carries. A document left out, as the order
 * once was, would print a company's note on three of its four documents.
 */
final class PrintedNotesFamilyTest extends TestCase
{
    private const string TEMPLATES = __DIR__.'/../../templates/pdf';

    /** Each document's template with the page it is drawn from. */
    private const array DOCUMENTS = [
        'invoice.html.twig' => InvoicePage::class,
        'quote.html.twig' => QuotePage::class,
        'delivery_note.html.twig' => DeliveryNotePage::class,
        'purchase_order.html.twig' => PurchaseOrderPage::class,
    ];

    public function testEveryDocumentWithARemarksBlockIsNamedHere(): void
    {
        $withRemarks = [];
        foreach (glob(self::TEMPLATES.'/*.html.twig') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'class="remarks"')) {
                $withRemarks[] = basename($file);
            }
        }
        sort($withRemarks);
        $named = array_keys(self::DOCUMENTS);
        sort($named);

        self::assertSame($named, $withRemarks, 'a printed document with a « Remarques » block is a member of this family');
    }

    public function testEveryDocumentPrintsTheCompanysNoteUnderItsOwnRemarks(): void
    {
        foreach (self::DOCUMENTS as $template => $page) {
            $html = (string) file_get_contents(self::TEMPLATES.'/'.$template);
            self::assertMatchesRegularExpression('/\{%-?\s*if header\.\w+ or page\.printedNotes\s*%\}/', $html, $template.': the block opens for the company\'s note alone');
            self::assertStringContainsString('{{ page.printedNotes|nl2br }}', $html, $template);
            self::assertTrue(property_exists($page, 'printedNotes'), $page.' carries the company\'s note');
        }
    }
}
