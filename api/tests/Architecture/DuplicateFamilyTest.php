<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * One canon for copying a document: every document a person writes line by line can be duplicated into a new draft,
 * at `POST …/{id}/duplicate`, which answers the copy. Only a document correcting another refuses (a credit note), and a
 * record no one types (a goods receipt, made by receiving an order) is not one of the family. A module whose model
 * holds lines and offers no copy would leave its screen without « Dupliquer » where the invoice has it.
 */
final class DuplicateFamilyTest extends TestCase
{
    private const string MODULES = __DIR__.'/../../src/Module';

    /** Models with lines that are not typed as a draft, with why. */
    private const array NOT_TYPED = [
        'Purchases/GoodsReceipt' => 'recorded by receiving an order, never written as a draft',
    ];

    /** Each model of the family and the address of its copy. */
    private const array COPIES = [
        'DeliveryNotes/DeliveryNote' => '/companies/{companyId}/delivery-notes/{deliveryNoteId}/duplicate',
        'Expenses/Expense' => '/companies/{companyId}/expenses/{expenseId}/duplicate',
        'Invoices/Invoice' => '/companies/{companyId}/invoices/{invoiceId}/duplicate',
        'Purchases/PurchaseOrder' => '/companies/{companyId}/purchase-orders/{purchaseOrderId}/duplicate',
        'Quotes/Quote' => '/companies/{companyId}/quotes/{quoteId}/duplicate',
    ];

    public function testEveryDocumentWrittenLineByLineIsDuplicated(): void
    {
        $withLines = [];
        foreach (glob(self::MODULES.'/*/Domain/Model/*.php') ?: [] as $model) {
            if (str_contains((string) file_get_contents($model), 'public function getLines()')) {
                $withLines[] = basename(\dirname($model, 3)).'/'.basename($model, '.php');
            }
        }
        sort($withLines);
        $family = array_keys(self::COPIES + self::NOT_TYPED);
        sort($family);
        self::assertSame($family, $withLines, 'every model holding lines is either copied or says why it is not typed');

        foreach (self::COPIES as $model => $route) {
            $module = strstr($model, '/', true);
            $resources = '';
            foreach (glob(self::MODULES.'/'.$module.'/Infrastructure/ApiPlatform/Resource/*.php') ?: [] as $resource) {
                $resources .= (string) file_get_contents($resource);
            }
            self::assertStringContainsString("uriTemplate: '".$route."'", $resources, $model.' is written line by line and offers no copy');
        }
    }
}
