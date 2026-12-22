<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\QuantityTotal;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Quotes\Domain\Model\Quote;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;

/**
 * What a printed quote shows: the quote, its figures, its customer and seller as the quote names them (as they were
 * the day it was sent, as they are today for a draft), and what the customer's settings say about printing it.
 */
final readonly class QuotePage
{
    /** Printed across a quote that is not yet sent. */
    public const string DRAFT = 'draft';
    /** Printed across a draft that will not be sent, or a sent quote no longer pursued. */
    public const string CANCELLED = 'cancelled';

    /**
     * @param self::DRAFT|self::CANCELLED|null $watermark
     * @param string                           $language   a language the catalogue prints documents in
     * @param list<QuantityTotal>              $quantities what the lines come to in each unit, empty for a single line
     * @param PrintedNames                     $names      what it calls its units and each of the company's taxes, by code; a tax code it lacks prints as itself
     */
    public function __construct(
        public Quote $quote,
        public DocumentTotals $totals,
        public CustomerSnapshot $customer,
        public SellerSnapshot $seller,
        public ?string $watermark,
        public string $language,
        public string $printedNotes,
        /** Whether the quote ends with the « Bon pour accord » block: date, name, signature and cachet. */
        public bool $signatureBlock,
        /** The company's `presentation.date-format` and `presentation.number-format`, `auto` for the language's. */
        public string $dateFormat = 'auto',
        public string $numberFormat = 'auto',
        /** The layout and accent it prints in: as sending kept them, or the company's today for a draft. */
        public DocumentDesign $design = new DocumentDesign(),
        /** What the discounts take off, printed as « Vous économisez … »; null where the company keeps it off or nothing is taken off. */
        public ?string $savings = null,
        public array $quantities = [],
        /** What fills the customer's exemption mention, `%reference%`; null leaves a mention that needs it unprinted. */
        public ?string $exemptionReference = null,
        public PrintedNames $names = new PrintedNames([], []),
        /** The total written out in words, null where its customer's settings keep it off (`document.amount_in_words`). */
        public ?string $amountInWords = null,
        /** Whether the company's IBAN and BIC print under the totals (`document.how_to_pay`), as an invoice's do. */
        public bool $howToPay = false,
        /** Who answered for the customer, as recorded or put right since: a quote keeps no print, so each shows today's. */
        public ?string $receiverName = null,
    ) {
    }
}
