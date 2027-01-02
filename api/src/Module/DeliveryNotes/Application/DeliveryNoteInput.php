<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application;

use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Shared\Application\Receivers\ReceiverChoice;
use Symfony\Component\Uid\Uuid;

/**
 * A delivery note as it is written: its customer and establishment by id (none: the company's default), its header, its
 * lines, and who will receive its goods as the person chose them, which the header carries once found.
 */
final readonly class DeliveryNoteInput
{
    /** @param list<DeliveryNoteLineInput> $lines */
    public function __construct(
        public Uuid $customerId,
        public ?Uuid $establishmentId,
        public DeliveryNoteHeader $header,
        public array $lines,
        public ?ReceiverChoice $receivedBy = null,
    ) {
    }

    /**
     * What a note says as it was typed, written again for a new draft: every value its lines state is stated, so the
     * copy does not start again from the product's price or taxes of today. A copy is a new delivery: its day, who
     * received the goods, the lot or serial handed over and the quote or invoice it delivered are not copied, so the
     * copy delivers nothing a document already sold and is invoiced as a note of its own. A customer or a product
     * merged away since is named by the one kept.
     */
    public static function copyOf(DeliveryNote $note): self
    {
        $header = $note->getHeader();

        return new self(
            $note->getCustomer()->standingFor()->getId(),
            $note->getEstablishment()->getId(),
            new DeliveryNoteHeader(null, $header->deliveryAddress, $header->customerReference, $header->remarksPrinted, $header->notesInternal),
            \array_map(static fn (DeliveryNoteLine $line): DeliveryNoteLineInput => new DeliveryNoteLineInput(
                $line->getProduct()?->standingFor()->getId(),
                $line->getDescription(),
                $line->getQuantity(),
                $line->getUnit()->getId(),
                $line->getUnitPriceNet(),
                \array_map(static fn (DeliveryNoteLineTax $tax): Uuid => $tax->getTaxComponent()->getId(), $line->getTaxes()),
            ), $note->getLines()),
        );
    }
}
