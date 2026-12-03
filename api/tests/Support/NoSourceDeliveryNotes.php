<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Inventory\Application\SourceDeliveryNotes;
use Symfony\Component\Uid\Uuid;

/** The inventory's `SourceDeliveryNotes` port for a unit test where no invoice came from a note; InventoryTest runs the real one. */
final readonly class NoSourceDeliveryNotes implements SourceDeliveryNotes
{
    public function ofLines(array $lineIds, Uuid $companyId): array
    {
        return [];
    }

    public function linesOf(Uuid $deliveryNoteId, Uuid $companyId): array
    {
        return [];
    }
}
