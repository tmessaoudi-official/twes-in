<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Inventory\Application\IssuedInvoices;
use Symfony\Component\Uid\Uuid;

/** The inventory's `IssuedInvoices` port for a unit test with no invoice issued; InventoryTest runs the real one. */
final readonly class NoIssuedInvoices implements IssuedInvoices
{
    public function issued(Uuid $companyId, Uuid $invoiceId): null
    {
        return null;
    }

    public function creditNotesOf(Uuid $companyId, Uuid $invoiceId): array
    {
        return [];
    }

    public function sharingGoods(Uuid $companyId, Uuid $invoiceId): array
    {
        return [];
    }

    public function creditNotesOfDeliveredLines(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        return [];
    }
}
