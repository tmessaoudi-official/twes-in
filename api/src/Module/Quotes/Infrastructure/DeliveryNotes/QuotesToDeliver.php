<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\DeliveryNotes;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Module\DeliveryNotes\Application\Quotes\DeliverableQuotes;
use App\Module\DeliveryNotes\Application\Quotes\QuoteLineToDeliver;
use App\Module\DeliveryNotes\Application\Quotes\QuoteToDeliver;
use App\Module\Quotes\Application\QuoteDeposit;
use App\Module\Quotes\Application\QuoteInvoices;
use App\Module\Quotes\Application\StandingInvoice;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\Model\QuoteLineTax;
use App\Module\Quotes\Domain\Repository\QuoteRepository;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * Answers the delivery notes' `DeliverableQuotes` port from this module's quotes: each as the customer accepted it, and
 * whether it is invoiced as a whole, discounted on the whole or has a deposit invoice that stands, and what of it is out
 * already, which the invoices' own port says.
 */
final readonly class QuotesToDeliver implements DeliverableQuotes
{
    public function __construct(private QuoteRepository $quotes, private QuoteInvoices $invoices)
    {
    }

    public function ofId(Company $company, Uuid $quoteId, bool $locked): ?QuoteToDeliver
    {
        $quote = $locked ? $this->quotes->lockedOfIdInCompany($quoteId, $company->getId()) : $this->quotes->ofIdInCompany($quoteId, $company->getId());

        return null === $quote ? null : $this->toDeliver($company, [$quote])[0];
    }

    public function ofLines(Company $company, array $quoteLineIds, bool $locked): array
    {
        return $this->toDeliver($company, $this->quotes->ofLineIdsInCompany($quoteLineIds, $company->getId(), $locked));
    }

    /**
     * What the invoices say is read once for all of them, so a page of notes costs the same whatever its quotes.
     *
     * @param list<Quote> $quotes
     *
     * @return ($quotes is non-empty-list<Quote> ? non-empty-list<QuoteToDeliver> : list<QuoteToDeliver>)
     */
    private function toDeliver(Company $company, array $quotes): array
    {
        if ([] === $quotes) {
            return [];
        }
        $deposits = $this->invoices->depositsOf($company, \array_map(static fn (Quote $quote): Uuid => $quote->getId(), $quotes));
        $standing = $this->invoices->standing($company, array_values(array_filter(\array_map(static fn (Quote $quote): ?Uuid => $quote->getInvoiceId(), $quotes))));
        $out = $this->invoices->goodsAlreadyOut($company, $quotes);

        return \array_map(static fn (Quote $quote): QuoteToDeliver => self::told($quote, $deposits[$quote->getId()->toRfc4122()] ?? [], $standing, $out), $quotes);
    }

    /**
     * @param list<QuoteDeposit>             $deposits
     * @param array<string, StandingInvoice> $standing the invoices that stand, by id
     * @param array<string, string>          $out      what of each line is out already, by line id
     */
    private static function told(Quote $quote, array $deposits, array $standing, array $out): QuoteToDeliver
    {
        $invoiceId = $quote->getInvoiceId();
        $invoice = null === $invoiceId ? null : ($standing[$invoiceId->toRfc4122()] ?? null);
        $discount = $quote->getHeader()->discountAmount;

        return new QuoteToDeliver(
            $quote->getId(),
            $quote->getNumber(),
            QuoteStatus::Accepted === $quote->getStatus(),
            $quote->getCustomer(),
            $quote->getEstablishment(),
            $quote->getHeader()->customerReference,
            null !== $invoice,
            $invoice?->number,
            null !== $discount && 0 !== Decimal::of($discount)->compare(0),
            [] !== array_filter($deposits, static fn (QuoteDeposit $deposit): bool => $deposit->stands),
            \array_map(static fn (QuoteLine $line): QuoteLineToDeliver => new QuoteLineToDeliver(
                $line->getId(),
                $line->getPosition(),
                $line->getProduct(),
                $line->getDescription(),
                $line->getQuantity(),
                $line->getUnit(),
                $line->getUnitPriceNet(),
                \array_map(static fn (QuoteLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes()),
                $line->getDiscountRate(),
                $line->getDiscountAmount(),
                $out[$line->getId()->toRfc4122()] ?? '0.000',
            ), $quote->getLines()),
            $quote->getTaxBasis(),
        );
    }
}
