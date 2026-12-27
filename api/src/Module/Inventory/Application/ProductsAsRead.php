<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use App\Module\Products\Domain\Model\Product;

/**
 * Whether the products a movement was decided on are still, once written, what they were when it was. A port this module
 * owns, answered by the products', so this module never reads their table itself. It runs inside the write's transaction.
 */
interface ProductsAsRead
{
    /**
     * Holds the products as a movement's foreign key is about to, waiting for a save of one under way, and names the
     * first whose unit, kind or tracking is no longer the one read; null when none moved.
     *
     * @param array<string, Product> $products by id
     */
    public function firstChanged(array $products): ?Product;
}
