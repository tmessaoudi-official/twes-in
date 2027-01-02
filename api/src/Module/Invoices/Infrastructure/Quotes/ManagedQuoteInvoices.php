<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Quotes;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\InvalidDocument;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Invoices\Application\Deposit\DepositDeductions;
use App\Module\Invoices\Application\Deposit\DepositWording;
use App\Module\Invoices\Application\GoodsAlreadyOut;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\Service\GoodsStillOut;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Domain\ValueObject\OperationCategory;
use App\Module\Products\Domain\Model\Product;
use App\Module\Quotes\Application\QuoteDeposit;
use App\Module\Quotes\Application\QuoteInvoices;
use App\Module\Quotes\Application\QuoteInvoicingRefused;
use App\Module\Quotes\Application\QuoteTargetInvoiceNotDraft;
use App\Module\Quotes\Application\QuoteTargetInvoiceNotFound;
use App\Module\Quotes\Application\StandingInvoice;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\Model\QuoteLineTax;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Answers the quotes' `QuoteInvoices` port through this module's own use case, audit and checks included: the draft
 * takes the quote's lines with the taxes they name today, its reference, its printed notes and its discount, and the
 * document taxes any new draft of the customer takes. A deposit is worked out from the quote as this module would
 * invoice it, and given back on the invoice of the whole (docs/fiscal FR.md and TN.md § 2b).
 */
final readonly class ManagedQuoteInvoices implements QuoteInvoices
{
    /** The unit a deposit line counts in: one, in UN/ECE Recommendation 20, which every preset ships. */
    private const string ONE = 'C62';

    public function __construct(
        private ManageInvoices $manage,
        private InvoiceRepository $invoices,
        private InvoiceTotals $totals,
        private CurrencyScales $scales,
        private DepositDeductions $deductions,
        private DepositWording $wording,
        private UnitRepository $units,
        private ClockInterface $clock,
        private FiscalPresets $presets,
        private GoodsAlreadyOut $goodsOut,
    ) {
    }

    public function draftFrom(Quote $quote, ?Uuid $actorUserId): Uuid
    {
        $company = $quote->getCompany();
        $header = $quote->getHeader();
        try {
            $invoice = $this->manage->createFromLines(
                $company,
                $quote->getEstablishment(),
                $quote->getCustomer(),
                new InvoiceHeader(customerReference: $header->customerReference, notesPrinted: $header->notesPrinted, discountAmount: $header->discountAmount),
                $this->withDepositsGivenBack($quote, $this->linesOf($quote, $this->stillOutOf($quote))),
                ['quoteId' => $quote->getId()->toRfc4122()],
                $actorUserId,
                $quote->getId(),
                taxBasis: $quote->getTaxBasis(),
            );
        } catch (InvalidInvoice $refused) {
            throw new QuoteInvoicingRefused($refused->field, $refused->getMessage(), $refused, $refused->reason, $refused->params);
        }

        return $invoice->getId();
    }

    public function addTo(Quote $quote, Uuid $invoiceId, ?Uuid $actorUserId): void
    {
        $company = $quote->getCompany();
        // Held until the transaction ends, so the draft checked is the draft the lines go on.
        $invoice = $this->invoices->lockedOfIdInCompany($invoiceId, $company->getId()) ?? throw new QuoteTargetInvoiceNotFound();
        if (InvoiceStatus::Draft !== $invoice->getStatus()) {
            throw new QuoteTargetInvoiceNotDraft(\sprintf('The invoice %s is not a draft any more: a quote is added only to a draft.', $invoice->getNumber() ?? $invoice->getId()->toRfc4122()), 'quote_target_not_draft');
        }
        if (InvoiceType::Invoice !== $invoice->getType() || $invoice->isDeposit()) {
            throw new QuoteInvoicingRefused('invoiceId', 'A quote is added to an invoice, never to a deposit invoice or a credit note.', null, 'quote_not_on_invoice');
        }
        if (!$invoice->getCustomer()->getId()->equals($quote->getCustomer()->standingFor()->getId()) || !$invoice->getEstablishment()->getId()->equals($quote->getEstablishment()->getId())) {
            throw new QuoteInvoicingRefused('invoiceId', 'A quote is added to an invoice of its customer and its establishment.', null, 'quote_other_party');
        }
        $discount = $quote->getHeader()->discountAmount;
        if (null !== $discount && 0 !== Decimal::of($discount)->compare(0)) {
            throw new QuoteInvoicingRefused('discountAmount', 'A quote with a discount on the whole is invoiced on a draft of its own: spread over the other lines of an invoice, it would move tax from one rate to another.', null, 'quote_discount_own_draft');
        }
        try {
            $this->manage->appendLines($company, $invoiceId, $this->withDepositsGivenBack($quote, $this->linesOf($quote, $this->stillOutOf($quote))), ['quoteId' => $quote->getId()->toRfc4122()], $actorUserId, $quote->getTaxBasis());
        } catch (InvalidInvoice $refused) {
            throw new QuoteInvoicingRefused($refused->field, $refused->getMessage(), $refused, $refused->reason, $refused->params);
        }
    }

    public function depositFrom(Quote $quote, ?string $percentage, ?string $amount, ?Uuid $actorUserId): Uuid
    {
        $company = $quote->getCompany();
        $field = null === $percentage ? 'depositAmount' : 'depositPercentage';
        if (TaxBasis::Inclusive === $quote->getTaxBasis()) {
            // The final invoice, on the quote's basis, could not give back a deposit charged net of tax.
            throw new QuoteInvoicingRefused($field, 'A quote typed tax included takes no deposit invoice: the invoice of the whole could not give it back.', null, 'deposit_taxes_included');
        }
        $scale = $this->scales->of($company->getCurrency());
        try {
            $whole = $this->wholeOf($quote);
            $tax = Decimal::of($whole->netAfterDocumentDiscount)->add(Decimal::of($whole->totalTax));
            if (null !== $amount && Decimal::of($amount)->compare($tax) >= 0) {
                throw new QuoteInvoicingRefused($field, \sprintf('A deposit is less than the quote, %s tax included.', Decimal::format($tax, $scale)), null, 'deposit_below_quote', ['amount' => Decimal::format($tax, $scale)]);
            }
            if (null !== $amount && 0 !== Decimal::round(Decimal::of($amount), $scale)->compare(Decimal::of($amount))) {
                throw new QuoteInvoicingRefused($field, \sprintf('The currency %s has %d decimals.', $company->getCurrency(), $scale), null, 'invalid_amount', ['decimals' => $scale]);
            }
            $share = null === $percentage ? Decimal::of((string) $amount)->div($tax, Decimal::WORKING_SCALE) : Decimal::of($percentage)->div(100, Decimal::WORKING_SCALE);

            // Each set of taxes the quote's lines carry, with what those lines come to after the quote's discount.
            $groups = [];
            foreach ($quote->getLines() as $index => $line) {
                $worked = $whole->lines[$index] ?? throw new \LogicException('The quote is totalled line by line.');
                $taxes = \array_map(static fn (QuoteLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes());
                $key = implode(',', \array_map(static fn (TaxComponent $tax): string => $tax->getId()->toRfc4122(), $taxes));
                $groups[$key] ??= [$taxes, Decimal::zero()];
                $groups[$key][1] = $groups[$key][1]->add(Decimal::of($worked->net)->sub(Decimal::of($worked->documentDiscount)));
            }
            $groups = array_values($groups);
            $exact = \array_map(static fn (array $group): Number => $group[1]->mul($share, Decimal::WORKING_SCALE), $groups);
            $nets = Decimal::allocate(Decimal::round(Decimal::sum($exact), $scale), $exact, $scale);

            $taken = Decimal::zero();
            foreach ($this->invoices->depositsOfQuotes($company->getId(), [$quote->getId()]) as $earlier) {
                $taken = $taken->add($this->totals->netStillCharged($earlier));
            }
            $left = Decimal::of($whole->netAfterDocumentDiscount)->sub($taken);
            if (Decimal::sum($nets)->compare($left) > 0) {
                throw new QuoteInvoicingRefused($field, \sprintf('The deposits of a quote never go beyond it: %s net of tax is left.', Decimal::format($left, $scale)), null, 'deposits_beyond_quote', ['amount' => Decimal::format($left, $scale)]);
            }

            $unit = $this->units->ofCodeInCompany(self::ONE, $company->getId())
                ?? throw new QuoteInvoicingRefused('unitId', \sprintf('A deposit line counts in the unit %s, which the company does not have.', self::ONE), null, 'deposit_unit_missing', ['unit' => self::ONE]);
            $description = $this->wording->depositLine($company, $this->deductions->language($company, $quote->getCustomer()->standingFor()), $quote->getNumber() ?? '', $percentage);
            $lines = [];
            foreach ($groups as $index => [$taxes]) {
                if (0 === $nets[$index]->compare(0)) {
                    continue;
                }
                $lines[] = new InvoiceLineDetails(null, $description, '1', $unit, Decimal::format($nets[$index], InvoiceLineDetails::PRICE_DECIMALS), null, $taxes);
            }
            if ([] === $lines) {
                throw new QuoteInvoicingRefused($field, 'A deposit this small comes to nothing in the currency.', null, 'deposit_too_small');
            }

            $invoice = $this->manage->createFromLines(
                $company,
                $quote->getEstablishment(),
                $quote->getCustomer(),
                // An advance is on the operations of its quote, which its own lines, naming no product, cannot say.
                new InvoiceHeader(customerReference: $quote->getHeader()->customerReference, operationCategory: $this->operationsOf($quote)),
                $lines,
                ['quoteId' => $quote->getId()->toRfc4122(), 'deposit' => true],
                $actorUserId,
                $quote->getId(),
                true,
            );
        } catch (InvalidInvoice $refused) {
            throw new QuoteInvoicingRefused($refused->field, $refused->getMessage(), $refused, $refused->reason, $refused->params);
        }

        return $invoice->getId();
    }

    public function depositsOf(Company $company, array $quoteIds): array
    {
        $deposits = [];
        foreach ($this->invoices->depositsOfQuotes($company->getId(), $quoteIds) as $deposit) {
            $quoteId = $deposit->getQuoteId() ?? throw new \LogicException('A deposit drawn from a quote names it.');
            $deposits[$quoteId->toRfc4122()][] = new QuoteDeposit($deposit->getId()->toRfc4122(), $deposit->getNumber(), $deposit->getStatus()->value, $this->totals->figures($deposit)->total, self::isStanding($deposit));
        }

        return $deposits;
    }

    public function standingOf(Company $company, Uuid $invoiceId): ?StandingInvoice
    {
        $invoice = $this->invoices->ofIdInCompany($invoiceId, $company->getId());

        return null !== $invoice && self::isStanding($invoice) ? new StandingInvoice($invoice->getNumber()) : null;
    }

    public function standing(Company $company, array $invoiceIds): array
    {
        // Most invoices were never corrected and stand as they are; only the others are read, with their credit notes.
        $standing = [];
        foreach ($this->invoices->uncorrectedOfIdsInCompany($invoiceIds, $company->getId()) as $id => $number) {
            $standing[$id] = new StandingInvoice($number);
        }
        $corrected = array_values(array_filter($invoiceIds, static fn (Uuid $id): bool => !isset($standing[$id->toRfc4122()])));
        foreach ([] === $corrected ? [] : $this->invoices->withCorrectionsOfIdsInCompany($corrected, $company->getId()) as $invoice) {
            if (self::isStanding($invoice)) {
                $standing[$invoice->getId()->toRfc4122()] = new StandingInvoice($invoice->getNumber());
            }
        }

        return $standing;
    }

    public function goodsAlreadyOut(Company $company, array $quotes): array
    {
        $standing = $this->standing($company, array_values(array_filter(\array_map(static fn (Quote $quote): ?Uuid => $quote->getInvoiceId(), $quotes))));
        $open = array_values(array_filter($quotes, static fn (Quote $quote): bool => !isset($standing[$quote->getInvoiceId()?->toRfc4122() ?? ''])));
        $gone = \array_map(fn (array $before): array => $this->goodsOut->gone(...$before), $this->goneBefore($company, $open));
        $out = [];
        foreach ($quotes as $quote) {
            $left = $gone[$quote->getId()->toRfc4122()] ?? [];
            foreach ([] === $left ? [] : $quote->getLines() as $line) {
                $product = $line->getProduct();
                $key = null === $product ? '' : GoodsStillOut::key($product, $line->getUnit());
                if (!isset($left[$key]) || $left[$key]->compare(0) <= 0) {
                    continue;
                }
                $quantity = Decimal::of($line->getQuantity());
                $taken = $left[$key]->compare($quantity) < 0 ? $left[$key] : $quantity;
                $left[$key] = $left[$key]->sub($taken);
                $out[$line->getId()->toRfc4122()] = Decimal::format($taken, 3);
            }
        }

        return $out;
    }

    /** Whether it still bills its quote: a draft abandoned never did, and one credited whole gave all of it back. */
    private static function isStanding(Invoice $invoice): bool
    {
        return InvoiceStatus::Cancelled !== $invoice->getStatus() && !$invoice->isCreditedWhole();
    }

    /** What the quote's operations are, where the company's law asks; null when a line names no product, for the person to say. */
    private function operationsOf(Quote $quote): ?OperationCategory
    {
        if (!$this->presets->get($quote->getCompany()->getFiscalPreset())->invoiceFields->operationCategory) {
            return null;
        }

        return OperationCategory::ofProducts(\array_map(static fn (QuoteLine $line): ?Product => $line->getProduct(), $quote->getLines()));
    }

    /**
     * The lines, followed by those giving back each of the quote's issued deposits no other invoice gives back.
     *
     * @param list<InvoiceLineDetails> $lines
     *
     * @return list<InvoiceLineDetails>
     *
     * @throws QuoteInvoicingRefused on `deposits` while one is still a draft or is credited in part: neither is left out unseen
     * @throws InvalidInvoice
     */
    private function withDepositsGivenBack(Quote $quote, array $lines): array
    {
        $company = $quote->getCompany();
        $language = $this->deductions->language($company, $quote->getCustomer()->standingFor());
        foreach ($this->invoices->depositsOfQuotes($company->getId(), [$quote->getId()]) as $deposit) {
            if (InvoiceStatus::Draft === $deposit->getStatus()) {
                throw new QuoteInvoicingRefused('deposits', \sprintf('The deposit invoice drafted %s is still a draft: issue or cancel it before invoicing the quote.', $deposit->getCreatedAt()->format('Y-m-d')), null, 'deposit_still_draft', ['day' => $deposit->getCreatedAt()->format('Y-m-d')]);
            }
            // A cancelled draft, one credited whole or one another invoice already gives back has nothing to give back here.
            if (!self::isStanding($deposit) || [] !== $this->invoices->givingBack($company->getId(), $deposit->getId())) {
                continue;
            }
            // Credited in part, it still charges the rest and cannot be deducted: left out, that rest would be charged twice.
            if (!$deposit->isDeductible()) {
                $number = $deposit->getNumber() ?? throw new \LogicException('A deposit credited in part is issued, so it is numbered.');
                throw new QuoteInvoicingRefused('deposits', \sprintf('The deposit invoice %s was credited in part: credit the rest of it before invoicing the quote.', $number), null, 'deposit_credited_in_part', ['reference' => $number]);
            }
            $lines = [...$lines, ...$this->deductions->linesGivingBack($company, $deposit->getId(), null, $language)];
        }

        return $lines;
    }

    /** What the invoice this quote had before, credited since, left with the customer: the next one bills it, and takes none of it out again. */
    private function stillOutOf(Quote $quote): GoodsStillOut
    {
        return $this->goodsOut->since(...$this->goneBefore($quote->getCompany(), [$quote])[$quote->getId()->toRfc4122()] ?? [null]);
    }

    /**
     * The invoice each quote had before the one it may be given now, by the quote's id: the one it names, issued or a draft
     * given up; or, when that draft was erased, the last issued one. With it, every issued invoice the quote was drafted into
     * or added to: what one of them no longer sold, nothing on it says it left with the one before.
     *
     * @param list<Quote> $quotes
     *
     * @return array<string, array{Invoice, list<Invoice>}>
     */
    private function goneBefore(Company $company, array $quotes): array
    {
        $ids = array_merge(...\array_map(static fn (Quote $quote): array => $quote->getInvoiceIds(), $quotes));
        $given = [];
        foreach ([] === $ids ? [] : $this->invoices->withCorrectionsOfIdsInCompany($ids, $company->getId()) as $invoice) {
            $given[$invoice->getId()->toRfc4122()] = $invoice;
        }
        $issued = [];
        foreach ($this->invoices->issuedOfQuotes($company->getId(), \array_map(static fn (Quote $quote): Uuid => $quote->getId(), $quotes)) as $invoice) {
            $issued[$invoice->getQuoteId()?->toRfc4122() ?? throw new \LogicException('An invoice drafted from a quote names it.')][$invoice->getId()->toRfc4122()] = $invoice;
        }
        $before = [];
        foreach ($quotes as $quote) {
            // In the order the quote was given them; one it does not say it was given, an older one, goes first.
            $ofQuote = $issued[$quote->getId()->toRfc4122()] ?? [];
            foreach ($quote->getInvoiceIds() as $id) {
                $own = $given[$id->toRfc4122()] ?? null;
                if (true === $own?->getStatus()->isIssued()) {
                    unset($ofQuote[$id->toRfc4122()]);
                    $ofQuote[$id->toRfc4122()] = $own;
                }
            }
            $invoice = $given[$quote->getInvoiceId()?->toRfc4122() ?? ''] ?? array_last($ofQuote);
            if (null !== $invoice) {
                $before[$quote->getId()->toRfc4122()] = [$invoice, array_values($ofQuote)];
            }
        }

        return $before;
    }

    /**
     * The quote's lines as an invoice takes them.
     *
     * @param GoodsStillOut|null $out what of its goods is out already, which the lines billing it say; null for its figures alone
     *
     * @return list<InvoiceLineDetails>
     */
    private function linesOf(Quote $quote, ?GoodsStillOut $out = null): array
    {
        $leftWith = \array_map(static fn (QuoteLine $line): ?Uuid => $out?->take($line->getProduct(), $line->getUnit(), $line->getQuantity()), $quote->getLines());

        // The quote keeps the product it offered; the invoice drafted from it names the one that product stands for now.
        return \array_map(static fn (QuoteLine $line, ?Uuid $leftWithLineId): InvoiceLineDetails => new InvoiceLineDetails(
            $line->getProduct()?->standingFor(),
            $line->getDescription(),
            $line->getQuantity(),
            $line->getUnit(),
            $line->getUnitPriceNet(),
            $line->getDiscountRate(),
            \array_map(static fn (QuoteLineTax $tax) => $tax->getTaxComponent(), $line->getTaxes()),
            discountAmount: $line->getDiscountAmount(),
            leftWithLineId: $leftWithLineId,
            alreadyOut: null !== $leftWithLineId,
        ), $quote->getLines(), $leftWith);
    }

    /**
     * What the quote comes to, worked out as the invoice of the whole would be, with no fixed charge: a deposit is a
     * share of the operation, each invoice taking its own charges.
     *
     * @throws InvalidInvoice
     */
    private function wholeOf(Quote $quote): DocumentTotals
    {
        $whole = Invoice::create($quote->getCompany(), $quote->getEstablishment(), $quote->getCustomer(), new InvoiceHeader(discountAmount: $quote->getHeader()->discountAmount), $this->linesOf($quote), [], $this->clock->now(), taxBasis: $quote->getTaxBasis());
        try {
            return $this->totals->of($whole);
        } catch (InvalidDocument $refused) {
            throw new InvalidInvoice($refused->field('quantity'), $refused->getMessage(), $refused->reason);
        }
    }
}
