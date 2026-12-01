<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\Inventory;

use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Inventory\Application\CancelledDeliveryNotes;
use Symfony\Component\Uid\Uuid;

/** Answers the inventory's `CancelledDeliveryNotes` port out of this module, within the company asked about only. */
final readonly class DeliveryNotesCancelled implements CancelledDeliveryNotes
{
    public function __construct(private DeliveryNoteRepository $notes)
    {
    }

    public function isCancelled(Uuid $deliveryNoteId, Uuid $companyId): bool
    {
        return DeliveryNoteStatus::Cancelled === $this->notes->ofIdInCompany($deliveryNoteId, $companyId)?->getStatus();
    }
}
