<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Delivery;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;

/**
 * Which goods of an invoice are delivered through notes after it is issued, said once for the notes and for the
 * invoice's own page: the lines of a product it billed itself, which left stock with it, never those a delivery note
 * handed over before (they are invoiced from that note), what an invoice before it had already handed over, nor the
 * deductions of a deposit; and what of each its issued credit notes took back into stock, which is no longer owed.
 */
final class GoodsToDeliver
{
    /** Whether the invoice's goods are delivered through notes: an issued invoice of goods, neither a draft, a credit note nor a deposit. */
    public static function delivered(Invoice $invoice): bool
    {
        return InvoiceType::Invoice === $invoice->getType() && !$invoice->isDeposit() && self::issued($invoice);
    }

    /** @return list<InvoiceLine> its lines of goods that left with it, in order, each for what of it did; none for a credit note or a deposit */
    public static function lines(Invoice $invoice): array
    {
        return $invoice->goodsLeavingWithIt();
    }

    /**
     * What the issued credit notes took back into stock, by the invoice line it came back from, as the invoice itself
     * tells it: the line a credit line gives back, or, for a returned line naming none, those of its product and unit.
     *
     * @return array<string, string> decimal quantities by invoice line id; a line nothing came back from is absent
     */
    public static function returned(Invoice $invoice): array
    {
        $back = $invoice->quantitiesCameBack();
        $returned = [];
        foreach (self::lines($invoice) as $line) {
            $id = $line->getId()->toRfc4122();
            if (isset($back[$id])) {
                // What was out before the invoice was the customer's to bring back first: only the rest is no longer owed.
                $returned[$id] = Decimal::format(Decimal::atLeastZero(Decimal::of($back[$id])->sub(Decimal::of($line->getAlreadyOutQuantity() ?? '0'))), 3);
            }
        }

        return $returned;
    }

    private static function issued(Invoice $invoice): bool
    {
        return $invoice->getStatus()->isIssued();
    }
}
