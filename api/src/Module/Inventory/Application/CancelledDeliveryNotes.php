<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Whether a delivery note is cancelled now, as this module needs it: a validation's move that runs after its note's
 * cancellation took nothing out yet, and the cancellation's move found nothing to bring back, so the goods must not leave.
 * A port this module owns, answered by the delivery notes', so neither calls into the other.
 */
interface CancelledDeliveryNotes
{
    public function isCancelled(Uuid $deliveryNoteId, Uuid $companyId): bool;
}
