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
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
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
    public function __construct(private InvoiceRepository $invoices)
    {
    }

    /**
     * What a new invoice in place of this one finds already out: nothing unless it is credited whole, or is a draft given
     * up, which took nothing out and leaves out what it was to bill again.
     *
     * @param list<Invoice> $ofItsSale the issued invoices of the same sale that no line of this one may name
     */
    public function since(?Invoice $earlier, array $ofItsSale = []): GoodsStillOut
    {
        if (null !== $earlier && InvoiceStatus::Cancelled === $earlier->getStatus()) {
            $others = $this->others($earlier, $ofItsSale);

            return GoodsStillOut::before($earlier, self::stillOut($others), self::stillOutWith($others));
        }
        if (null === $earlier || InvoiceType::Invoice !== $earlier->getType() || $earlier->isDeposit() || !$earlier->getStatus()->isIssued() || !$earlier->isCreditedWhole()) {
            return GoodsStillOut::none();
        }

        $others = $this->others($earlier, $ofItsSale);

        return GoodsStillOut::since($earlier, self::stillOut([$earlier, ...$others]), self::stillOutWith($others));
    }

    /**
     * What went out with this invoice, or with one made in its place, and never came back, whoever bills it now: what
     * nobody owes the customer any more, so no other document hands it over a second time. One never issued took nothing
     * out itself.
     *
     * @param list<Invoice> $ofItsSale the issued invoices of the same sale that no line of this one may name
     *
     * @return array<string, Number> by GoodsStillOut::key()
     */
    public function gone(Invoice $invoice, array $ofItsSale = []): array
    {
        $gone = [];
        foreach ([...($invoice->getStatus()->isIssued() ? [$invoice] : []), ...$this->others($invoice, $ofItsSale)] as $each) {
            $back = $each->quantitiesCameBack();
            foreach (self::goodsOf($each) as $key => $lines) {
                foreach ($lines as $line) {
                    $gone[$key] = ($gone[$key] ?? Decimal::zero())->add(Decimal::of($line->getQuantityLeaving()))->sub(Decimal::of($back[$line->getId()->toRfc4122()] ?? '0'));
                }
            }
        }

        return $gone;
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
        $named = array_values(array_filter(\array_map(static fn (InvoiceLine $line): ?Uuid => $line->getLeftWithLineId(), $invoice->getLines())));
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
        $out = self::stillOut($this->others($draft));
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

    /**
     * @param list<Invoice> $ofItsSale the issued invoices of the same sale, itself among them or not
     *
     * @return list<Invoice> the issued invoices of the same goods, itself left out
     */
    private function others(Invoice $invoice, array $ofItsSale = []): array
    {
        $companyId = $invoice->getCompany()->getId();
        $others = [];
        foreach ([$invoice, ...$ofItsSale] as $one) {
            // One already reached shares its goods with all those reached from it.
            if (isset($others[$one->getId()->toRfc4122()])) {
                continue;
            }
            $others[$one->getId()->toRfc4122()] = $one;
            foreach ($this->invoices->withCorrectionsOfIdsInCompany($this->invoices->idsSharingGoods($companyId, $one->getId()), $companyId) as $other) {
                $others[$other->getId()->toRfc4122()] ??= $other;
            }
        }
        unset($others[$invoice->getId()->toRfc4122()]);

        return array_values($others);
    }

    /**
     * The first line each of the goods left with and never came back to, of the invoices credited whole.
     *
     * @param list<Invoice> $sharing the issued invoices of the goods
     *
     * @return array<string, Uuid> by GoodsStillOut::key()
     */
    private static function stillOutWith(array $sharing): array
    {
        $with = [];
        foreach ($sharing as $invoice) {
            $back = $invoice->isCreditedWhole() ? $invoice->quantitiesCameBack() : [];
            foreach ($invoice->isCreditedWhole() ? self::goodsOf($invoice) : [] as $key => $lines) {
                foreach ($lines as $line) {
                    if (Decimal::of($line->getQuantityLeaving())->compare(Decimal::of($back[$line->getId()->toRfc4122()] ?? '0')) > 0) {
                        $with[$key] ??= $line->getId();
                    }
                }
            }
        }

        return $with;
    }

    /**
     * @param list<Invoice> $sharing the issued invoices of the goods
     *
     * @return array<string, Number> by GoodsStillOut::key()
     */
    private static function stillOut(array $sharing): array
    {
        $out = [];
        foreach ($sharing as $invoice) {
            $stands = !$invoice->isCreditedWhole();
            $back = $stands ? [] : $invoice->quantitiesCameBack();
            foreach (self::goodsOf($invoice) as $key => $lines) {
                foreach ($lines as $line) {
                    // Standing, it bills what left with it: only what it found out already is taken from the others.
                    $out[$key] = ($out[$key] ?? Decimal::zero())->add($stands
                        ? Decimal::of('0')->sub(Decimal::of($line->getAlreadyOutQuantity() ?? '0'))
                        : Decimal::of($line->getQuantityLeaving())->sub(Decimal::of($back[$line->getId()->toRfc4122()] ?? '0')));
                }
            }
        }

        return $out;
    }

    /**
     * An invoice's lines of goods it handed over itself. Those a delivery note handed over are the note's: an invoice
     * credited whole leaves them on it, to be billed again from it.
     *
     * @return array<string, list<InvoiceLine>> by GoodsStillOut::key()
     */
    private static function goodsOf(Invoice $invoice): array
    {
        $goods = [];
        foreach ($invoice->getLines() as $line) {
            $product = $line->getProduct();
            if (null !== $product && $line->billsGoods() && null === $line->getSourceDeliveryNoteLineId()) {
                $goods[GoodsStillOut::key($product, $line->getUnit())][] = $line;
            }
        }

        return $goods;
    }

    private static function least(Number $one, Number $other): Number
    {
        return $one->compare($other) < 0 ? $one : $other;
    }
}
