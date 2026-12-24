<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use Symfony\Component\Uid\Uuid;

/**
 * A line as it is written. What a line naming a product leaves out comes from that product: its name, its unit, its
 * price, and its default taxes the customer's regime charges; a line without a product states all of them. A discount
 * left out is no discount. A line of a draft drafted from delivery notes names the delivery note line it invoices. A
 * line naming a deposit invoice gives that deposit back, and everything else it says is the API's to write.
 */
final readonly class InvoiceLineInput
{
    /**
     * @param list<Uuid>|null $taxComponentIds          null for the product's default taxes; an empty list for none
     * @param Uuid|null       $sourceDeliveryNoteLineId only one its draft already invoices
     * @param string|null     $lotCode                  the lot or serial sold, for a product tracked by one
     * @param bool            $returned                 the goods of a credit note's line came back to stock
     * @param Uuid|null       $deductsInvoiceId         a deposit invoice of the customer, given back on this document
     * @param string|null     $discountAmount           the line's whole discount as an amount, in place of a rate
     * @param string|null     $section                  the title of the section the line opens; null for none
     * @param Uuid|null       $creditedLineId           on a credit note, the line of its invoice it gives back
     * @param Uuid|null       $leftWithLineId           the line of an earlier invoice its goods left with, only one its draft already names
     * @param bool            $alreadyOut               its goods are still out since that line
     */
    public function __construct(
        public ?Uuid $productId,
        public ?string $description,
        public string $quantity,
        public ?Uuid $unitId = null,
        public ?string $unitPriceNet = null,
        public ?string $discountRate = null,
        public ?array $taxComponentIds = null,
        public ?Uuid $sourceDeliveryNoteLineId = null,
        public ?string $lotCode = null,
        public bool $returned = false,
        public ?Uuid $deductsInvoiceId = null,
        public ?string $discountAmount = null,
        public ?string $section = null,
        public ?Uuid $creditedLineId = null,
        public ?Uuid $leftWithLineId = null,
        public bool $alreadyOut = false,
    ) {
    }
}
