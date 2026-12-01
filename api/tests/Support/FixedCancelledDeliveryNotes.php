<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Inventory\Application\CancelledDeliveryNotes;
use Symfony\Component\Uid\Uuid;

/** The delivery notes a test says are cancelled, whatever company asks. */
final class FixedCancelledDeliveryNotes implements CancelledDeliveryNotes
{
    /** @var list<Uuid> */
    public array $cancelled = [];

    public function isCancelled(Uuid $deliveryNoteId, Uuid $companyId): bool
    {
        return array_any($this->cancelled, static fn (Uuid $id): bool => $id->equals($deliveryNoteId));
    }
}
