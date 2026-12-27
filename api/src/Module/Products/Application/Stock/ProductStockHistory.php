<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application\Stock;

use Symfony\Component\Uid\Uuid;

/**
 * Whether stock was moved for a product by a movement that stands: one taken back, by hand or with the import that wrote
 * it, and the one taking it back leave nothing in the old unit, so goods received by mistake do not hold the product for
 * good. Goods a delivery note took out hold it even once the note is cancelled: they left on a numbered document. Stock is the sum of its movements in the product's unit, so a product with
 * movements keeps its unit and stays goods. A port, so products name no class of the inventory module, which depends on
 * them and not the reverse; it answers whether that module is switched on or not, since its data is kept.
 */
interface ProductStockHistory
{
    public function hasMovements(Uuid $productId, Uuid $companyId): bool;
}
