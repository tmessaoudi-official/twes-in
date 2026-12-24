<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Invoicing;

use Symfony\Component\Uid\Uuid;

/**
 * An invoice taking lines of notes, neither cancelled nor credited whole with nothing brought back: its id, its number once it has one, its status as the invoices
 * name it, and which of the lines asked about it carries.
 */
final readonly class CarryingInvoice
{
    /**
     * @param list<string> $deliveryNoteLineIds
     * @param bool         $creditedWhole       whether it bills nothing any more, and takes only what came back into stock
     */
    public function __construct(public Uuid $id, public ?string $number, public string $status, public array $deliveryNoteLineIds, public bool $creditedWhole = false)
    {
    }
}
