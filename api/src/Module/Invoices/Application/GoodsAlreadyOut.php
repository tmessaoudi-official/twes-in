<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\Service\GoodsStillOut;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * Goods an invoice took out of stock are not taken out again by the invoice made in its place. Credited without its goods
 * coming back, an invoice leaves them with its customer: a draft of the same sale says they are already out, and issuing
 * it moves only what is not. How much is still out is counted over every invoice of those goods, one drafted from
 * another: what each took out, less what its credit notes brought back, less what an invoice still standing bills.
 */
final readonly class GoodsAlreadyOut
{
    public function __construct(private InvoiceRepository $invoices, private SourceDeliveryNoteLines $noteLines)
    {
    }

    /** What a new invoice in place of this one finds already out: nothing unless it is credited whole. */
    public function since(?Invoice $earlier): GoodsStillOut
    {
        if (null === $earlier || InvoiceType::Invoice !== $earlier->getType() || $earlier->isDeposit() || !$earlier->getStatus()->isIssued() || !$earlier->isCreditedWhole()) {
            return GoodsStillOut::none();
        }

        return GoodsStillOut::since($earlier, $this->stillOut($earlier, [$earlier, ...$this->others($earlier)]));
    }

    /**
     * Fixes on a draft about to be issued how much of each line saying so is out already. The other invoices of its goods
     * are held until the transaction ends, so two drafts issued at once cannot both count the same piece.
     */
    public function settle(Invoice $draft): void
    {
        if (!array_any($draft->getLines(), static fn (InvoiceLine $line): bool => $line->isAlreadyOut())) {
            return;
        }
        $companyId = $draft->getCompany()->getId();
        foreach ($this->invoices->idsSharingGoods($companyId, $draft->getId()) as $id) {
            $this->invoices->lockedOfIdInCompany($id, $companyId);
        }
        $available = $this->available($draft);
        foreach ($draft->getLines() as $line) {
            if ($line->isAlreadyOut()) {
                $line->fixAlreadyOut(Decimal::format(self::least(Decimal::of($line->getQuantity()), Decimal::of($available[$line->getId()->toRfc4122()] ?? '0')), 3));
            }
        }
    }

    /**
     * For each line of the invoice naming where its goods left: that invoice, and how much of the line is out already.
     * On a draft, the most it may count so, whatever it bills and says now; once issued, what issuing fixed.
     *
     * @return array<string, array{invoice: Invoice, quantity: string|null}> by line id
     */
    public function told(Invoice $invoice): array
    {
        $named = array_values(array_filter(array_map(static fn (InvoiceLine $line): ?Uuid => $line->getLeftWithLineId(), $invoice->getLines())));
        if ([] === $named) {
            return [];
        }
        $leftWith = [];
        foreach ($this->invoices->ofLineIdsInCompany($named, $invoice->getCompany()->getId(), false) as $earlier) {
            foreach ($earlier->getLines() as $line) {
                $leftWith[$line->getId()->toRfc4122()] = $earlier;
            }
        }
        $available = $invoice->getStatus()->isIssued() ? [] : $this->available($invoice);
        $told = [];
        foreach ($invoice->getLines() as $line) {
            $earlier = $leftWith[$line->getLeftWithLineId()?->toRfc4122() ?? ''] ?? null;
            if (null !== $earlier) {
                $id = $line->getId()->toRfc4122();
                $told[$id] = ['invoice' => $earlier, 'quantity' => $line->getAlreadyOutQuantity() ?? $available[$id] ?? null];
            }
        }

        return $told;
    }

    /**
     * How much of what is still out each line naming where its goods left may count, the lines before it served first.
     *
     * @return array<string, string> by line id
     */
    private function available(Invoice $draft): array
    {
        $out = $this->stillOut($draft, $this->others($draft));
        $available = [];
        foreach ($draft->getLines() as $line) {
            $product = $line->getProduct();
            if (null === $product || null === $line->getLeftWithLineId()) {
                continue;
            }
            $key = GoodsStillOut::key($product, $line->getUnit());
            $left = Decimal::atLeastZero($out[$key] ?? Decimal::zero());
            $available[$line->getId()->toRfc4122()] = Decimal::format($left, 3);
            if ($line->isAlreadyOut()) {
                $out[$key] = $left->sub(self::least($left, Decimal::of($line->getQuantity())));
            }
        }

        return $available;
    }

    /** @return list<Invoice> the issued invoices of the same goods, itself left out */
    private function others(Invoice $invoice): array
    {
        $companyId = $invoice->getCompany()->getId();

        return $this->invoices->withCorrectionsOfIdsInCompany($this->invoices->idsSharingGoods($companyId, $invoice->getId()), $companyId);
    }

    /**
     * @param list<Invoice> $sharing the issued invoices of the goods
     *
     * @return array<string, Number> by GoodsStillOut::key()
     */
    private function stillOut(Invoice $for, array $sharing): array
    {
        $handed = $this->handedByNotes($for->getCompany()->getId(), $sharing);
        $out = [];
        foreach ($sharing as $invoice) {
            $stands = !$invoice->isCreditedWhole();
            $back = $stands ? [] : $invoice->quantitiesCameBack();
            foreach ($invoice->getLines() as $line) {
                $product = $line->getProduct();
                if (true !== $product?->isGoods() || null !== $line->getDeduction()) {
                    continue;
                }
                $key = GoodsStillOut::key($product, $line->getUnit());
                $before = $out[$key] ?? Decimal::zero();
                if ($stands) {
                    // It bills what left with it: only what it found out already is taken from the others.
                    $out[$key] = $before->sub(Decimal::of($line->getAlreadyOutQuantity() ?? '0'));

                    continue;
                }
                $returned = Decimal::of($back[$line->getId()->toRfc4122()] ?? '0');
                $took = Decimal::of($line->getQuantityLeaving());
                $source = $line->getSourceDeliveryNoteLineId()?->toRfc4122();
                if (null !== $source) {
                    // Its note handed the goods over: a note cancelled took them back, and another invoice of it bills them.
                    $took = self::least($took, ($handed[$source] ?? Decimal::zero())->add($returned));
                }
                $out[$key] = $before->add($took)->sub($returned);
            }
        }

        return $out;
    }

    /**
     * What each delivery note line invoiced by an invoice credited whole still leaves to invoice, by its id.
     *
     * @param list<Invoice> $sharing
     *
     * @return array<string, Number>
     */
    private function handedByNotes(Uuid $companyId, array $sharing): array
    {
        $ids = [];
        foreach ($sharing as $invoice) {
            foreach ($invoice->isCreditedWhole() ? $invoice->getLines() : [] as $line) {
                $source = $line->getSourceDeliveryNoteLineId();
                if (null !== $source) {
                    $ids[$source->toRfc4122()] = $source;
                }
            }
        }
        $ids = array_values($ids);
        if ([] === $ids) {
            return [];
        }
        $invoiced = $this->invoices->invoicedQuantities($companyId, $ids);
        $left = [];
        foreach ($this->noteLines->ofIds($ids, $companyId) as $id => $line) {
            $left[$id] = $line->cancelled ? Decimal::zero() : Decimal::atLeastZero(Decimal::of($line->quantity)->sub(Decimal::of($invoiced[$id] ?? '0')));
        }

        return $left;
    }

    private static function least(Number $one, Number $other): Number
    {
        return $one->compare($other) < 0 ? $one : $other;
    }
}
