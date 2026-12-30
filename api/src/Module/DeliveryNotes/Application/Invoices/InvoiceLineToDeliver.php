<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Invoices;

use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Module\DeliveryNotes\Domain\ValueObject\ChargedTax;
use App\Module\Products\Domain\Model\Product;
use Symfony\Component\Uid\Uuid;

/**
 * One line of an issued invoice whose goods it billed itself: what a note delivering it keeps (its product, unit, price
 * and taxes), and what of it came back to stock through the credit notes issued against it, which is no longer owed.
 */
final readonly class InvoiceLineToDeliver
{
    /**
     * @param list<TaxComponent>        $taxes
     * @param string                    $returned       the decimal quantity the issued credit notes of the line took back into stock
     * @param string|null               $discountRate   the line's own discount as a rate, null when it has none, when it is an
     *                                                  amount, or when the invoice also has one on the whole
     * @param string|null               $discountAmount what the invoice took off the whole line, its part of a discount on the
     *                                                  whole invoice included
     * @param array<string, ChargedTax> $charged        what it charged of each of its taxes, by the tax's id
     */
    public function __construct(
        public Uuid $id,
        public int $position,
        public Product $product,
        public string $description,
        public string $quantity,
        public Unit $unit,
        public string $unitPriceNet,
        public array $taxes,
        public string $returned,
        public ?string $discountRate,
        public ?string $discountAmount,
        public array $charged,
    ) {
    }
}
