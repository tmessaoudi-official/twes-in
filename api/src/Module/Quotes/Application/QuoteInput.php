<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\Model\QuoteLineTax;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use Symfony\Component\Uid\Uuid;

/** A quote as it is written: its customer and establishment by id (none: the company's default), its header and its lines. */
final readonly class QuoteInput
{
    /** @param list<QuoteLineInput> $lines */
    public function __construct(
        public Uuid $customerId,
        public ?Uuid $establishmentId,
        public QuoteHeader $header,
        public array $lines,
    ) {
    }

    /**
     * What a quote says as it was typed, written again for a new draft: every value its lines state is stated, so the
     * copy does not start again from the product's price or taxes of today. What sending or an answer gave it is not
     * typing and is not copied; a customer or a product merged away since is named by the one kept.
     */
    public static function copyOf(Quote $quote): self
    {
        return new self(
            $quote->getCustomer()->standingFor()->getId(),
            $quote->getEstablishment()->getId(),
            $quote->getHeader(),
            \array_map(static fn (QuoteLine $line): QuoteLineInput => new QuoteLineInput(
                $line->getProduct()?->standingFor()->getId(),
                $line->getDescription(),
                $line->getQuantity(),
                $line->getUnit()->getId(),
                $line->getUnitPriceNet(),
                $line->getDiscountRate(),
                \array_map(static fn (QuoteLineTax $tax): Uuid => $tax->getTaxComponent()->getId(), $line->getTaxes()),
                $line->getDiscountAmount(),
            ), $quote->getLines()),
        );
    }
}
