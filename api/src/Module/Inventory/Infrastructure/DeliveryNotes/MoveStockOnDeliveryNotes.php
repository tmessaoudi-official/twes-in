<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\DeliveryNotes;

use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteCancelled;
use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteValidated;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Inventory\Application\Replay\StockMoveFailures;
use App\Module\Inventory\Application\Watch\TellStockKeepers;
use App\Module\Inventory\Domain\ValueObject\FailedMove;
use App\Module\Inventory\Infrastructure\Invoices\MoveStockOnInvoices;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Moves stock when a delivery note is validated or cancelled, run by the worker from the outbox once the note is stored.
 * A line that moved no stock, or a move that failed, is logged and told to the people who keep the company's stock and
 * to whoever acted, and `app:stock:replay-delivery-note` moves a failed note again. Only a failure that could not be
 * recorded throws, so the worker sends the message again rather than lose the only trace a person could act on.
 *
 * Where « Sortie sans stock enregistré » refuses or asks, the sale was taken out inside the validation, under the stock's
 * locks (SaleStock::takeOut): this move finds it and takes nothing more.
 */
#[AsEventListener(event: DeliveryNoteValidated::class, method: 'onValidated')]
#[AsEventListener(event: DeliveryNoteCancelled::class, method: 'onCancelled')]
final readonly class MoveStockOnDeliveryNotes
{
    public function __construct(private MoveStockForDeliveryNotes $move, private TellStockKeepers $tell, private LoggerInterface $logger, private StockMoveFailures $failures, private MoveStockOnInvoices $invoices)
    {
    }

    public function onValidated(DeliveryNoteValidated $event): void
    {
        try {
            $reasons = $this->move->validated($event->deliveryNoteId, $event->companyId, $event->establishmentId, $event->lines);
        } catch (\Throwable $failure) {
            $this->logger->error('Delivery note {number} was validated, but its stock could not be moved: {failure}.', ['number' => $event->number, 'failure' => $failure->getMessage(), 'exception' => $failure]);
            $this->failures->record($event->companyId, FailedMove::DeliveryNote, $event->deliveryNoteId, $event->number);
            $this->told(fn () => $this->tell->deliveryNoteMovedNoStock($event->companyId, $event->deliveryNoteId, $event->number, $event->actorId));

            return;
        }
        foreach ($reasons as $reason) {
            $this->logger->warning('Delivery note {number} was validated, but {reason}.', ['number' => $event->number, 'reason' => $reason]);
        }
        if ([] !== $reasons) {
            $this->told(fn () => $this->tell->deliveryNoteLeftLinesOut($event->companyId, $event->deliveryNoteId, $event->number, $event->actorId));
        }
        // Nothing orders the worker's messages: a credit note of an invoice built from this note may have run first.
        $this->invoices->afterDeliveryNoteMoved($event->companyId, $event->deliveryNoteId);
    }

    public function onCancelled(DeliveryNoteCancelled $event): void
    {
        try {
            $kept = $this->move->cancelled($event->deliveryNoteId, $event->companyId);
        } catch (\Throwable $failure) {
            $this->logger->error('Delivery note {number} was cancelled, but its stock could not be returned: {failure}.', ['number' => $event->number, 'failure' => $failure->getMessage(), 'exception' => $failure]);
            $this->failures->record($event->companyId, FailedMove::DeliveryNoteCancelled, $event->deliveryNoteId, $event->number);
            $this->told(fn () => $this->tell->deliveryNoteMovedNoStock($event->companyId, $event->deliveryNoteId, $event->number, $event->actorId));

            return;
        }
        // Nobody is told: the piece is in stock once, as it should be, so nothing is left to do.
        foreach ($kept as $reason) {
            $this->logger->notice('Delivery note {number} was cancelled, but {reason}.', ['number' => $event->number, 'reason' => $reason]);
        }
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
