<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Invoices;

use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Inventory\Application\Replay\StockMoveFailures;
use App\Module\Inventory\Application\Returns\GoodsReturned;
use App\Module\Inventory\Application\SourceDeliveryNotes;
use App\Module\Inventory\Application\Watch\TellStockKeepers;
use App\Module\Inventory\Domain\ValueObject\FailedMove;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Invoices\Domain\ValueObject\InvoicedQuantity;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

/**
 * Takes an invoice's own goods out of stock when it is issued, and brings back what a credit note's returned lines name
 * when the credit note is, from the invoice's own sale or from the delivery notes it was built from, run by the worker
 * from the outbox once the document is stored. A line that moved no stock, or a move that failed, is logged and told to
 * the people who keep the company's stock and to whoever issued it; only a failure that could not be recorded throws, so
 * the worker sends the message again rather than lose the only trace a person could act on. A credit note takes nothing out, and an invoice takes nothing a delivery note
 * already handed over. Where « Sortie sans stock enregistré » refuses or asks, the sale was taken out inside the issue,
 * under the stock's locks (SaleStock::takeOut): this move finds it and takes nothing more. Nothing orders the worker's
 * messages, so a credit note's return can run before its invoice's sale was moved, find no sale and bring nothing back:
 * the sale, once moved, runs again the return of every credit note correcting it, and whoever was told its goods had not
 * come back is told they did.
 */
#[AsEventListener(event: InvoiceIssued::class)]
final readonly class MoveStockOnInvoices
{
    public function __construct(private MoveStockForDeliveryNotes $move, private TellStockKeepers $tell, private LoggerInterface $logger, private SourceDeliveryNotes $notes, private StockMoveFailures $failures, private IssuedInvoices $invoices)
    {
    }

    public function __invoke(InvoiceIssued $event): void
    {
        match ($event->type) {
            InvoiceType::CreditNote => $this->returned($event),
            InvoiceType::Invoice => $this->sold($event),
        };
    }

    private function sold(InvoiceIssued $event): void
    {
        if ([] === $event->directLines) {
            return;
        }
        $lines = \array_map(static fn (InvoicedQuantity $line): DeliveredQuantity => new DeliveredQuantity($line->productId, $line->quantity, $line->unitId, $line->lotCode), $event->directLines);
        try {
            $reasons = $this->move->invoiced($event->invoiceId, $event->companyId, $event->establishmentId, $lines);
        } catch (\Throwable $failure) {
            $this->logger->error('Invoice {number} was issued, but its stock could not be moved: {failure}.', ['number' => $event->number, 'failure' => $failure->getMessage(), 'exception' => $failure]);
            $this->failures->record($event->companyId, FailedMove::Invoice, $event->invoiceId, $event->number);
            $this->told(fn () => $this->tell->invoiceMovedNoStock($event->companyId, $event->invoiceId, $event->number, $event->actorId));

            return;
        }
        foreach ($reasons as $reason) {
            $this->logger->warning('Invoice {number} was issued, but {reason}.', ['number' => $event->number, 'reason' => $reason]);
        }
        if ([] !== $reasons) {
            $this->told(fn () => $this->tell->invoiceLeftLinesOut($event->companyId, $event->invoiceId, $event->number, $event->actorId));
        }
        // A return already made finds its goods back and brings nothing twice; what one could not return was said when
        // it ran, and is not said again here, only that it is made since.
        foreach ($this->invoices->creditNotesOf($event->companyId, $event->invoiceId) as $credit) {
            $this->returnedSince($credit);
        }
    }

    /**
     * A delivery note's move made after the credit notes of an invoice built from it: what their returns found no sale
     * for comes back now, once, and what is still missing is not said again.
     */
    public function afterDeliveryNoteMoved(Uuid $companyId, Uuid $deliveryNoteId): void
    {
        foreach ($this->invoices->creditNotesOfDeliveredLines($companyId, $this->notes->linesOf($deliveryNoteId, $companyId)) as $credit) {
            $this->returnedSince($credit);
        }
    }

    /**
     * A return run again because the sale it waited for has moved: its own failed move, if one was recorded, is settled
     * once its goods are all back, since « À surveiller » would go on asking a person for what is done.
     */
    private function returnedSince(InvoiceIssued $credit): void
    {
        if (null !== $this->returned($credit, sayLeftOut: false) && $this->move->allBack($credit->invoiceId, $credit->companyId, self::linesBack($credit))) {
            $this->failures->madeGood($credit->companyId, FailedMove::CreditNote, $credit->invoiceId);
        }
    }

    /** Brings back what a credit note's returned lines name and has not brought back yet; null when it failed again. */
    public function returned(InvoiceIssued $event, bool $sayLeftOut = true): ?GoodsReturned
    {
        if (null === $event->correctsInvoiceId || [] === $event->returnedLines) {
            return new GoodsReturned([], true);
        }
        $lines = self::linesBack($event);
        try {
            // Goods the corrected invoice found out already left with an earlier one: they come back against that sale.
            $others = $this->invoices->sharingGoods($event->companyId, $event->correctsInvoiceId);
            $delivered = array_merge($event->correctedSourceLineIds, ...\array_map(static fn (InvoiceIssued $other): array => $other->sourceDeliveryNoteLineIds, $others));
            $back = $this->move->returned($event->invoiceId, $event->correctsInvoiceId, $event->companyId, $lines, $this->notes->ofLines($delivered, $event->companyId), \array_map(static fn (InvoiceIssued $other): Uuid => $other->invoiceId, $others));
        } catch (\Throwable $failure) {
            $this->logger->error('Credit note {number} was issued, but its goods could not be returned to stock: {failure}.', ['number' => $event->number, 'failure' => $failure->getMessage(), 'exception' => $failure]);
            $this->failures->record($event->companyId, FailedMove::CreditNote, $event->invoiceId, $event->number);
            $this->told(fn () => $this->tell->creditMovedNoStock($event->companyId, $event->invoiceId, $event->number, $event->actorId));

            return null;
        }
        // Settled, a line left out names a piece in stock already, as a cancelled note's: nobody is told, as nothing is
        // left to do.
        foreach ($back->leftOut as $reason) {
            $this->logger->log($back->settled ? LogLevel::NOTICE : LogLevel::WARNING, 'Credit note {number} was issued, but {reason}.', ['number' => $event->number, 'reason' => $reason]);
        }
        if (!$back->settled && [] !== $back->leftOut && $sayLeftOut) {
            $this->told(fn () => $this->tell->creditLinesNotReturned($event->companyId, $event->invoiceId, $event->number, $event->actorId));
        }
        if ([] === $back->leftOut && $this->move->allBack($event->invoiceId, $event->companyId, $lines)) {
            $this->told(fn () => $this->tell->creditLinesReturned($event->companyId, $event->invoiceId, $event->number));
        }

        return $back;
    }

    /** @return list<DeliveredQuantity> */
    private static function linesBack(InvoiceIssued $credit): array
    {
        return \array_map(static fn (InvoicedQuantity $line): DeliveredQuantity => new DeliveredQuantity($line->productId, $line->quantity, $line->unitId, $line->lotCode), $credit->returnedLines);
    }

    /** Telling is best effort: the failure is recorded already, and « À surveiller » shows it. */
    private function told(\Closure $tell): void
    {
        try {
            $tell();
        } catch (\Throwable $failure) {
            $this->logger->error('Stock keepers could not be told: {failure}.', ['failure' => $failure->getMessage(), 'exception' => $failure]);
        }
    }
}
