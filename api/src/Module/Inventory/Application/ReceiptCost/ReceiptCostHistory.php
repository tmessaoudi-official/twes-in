<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

/** A receipt's unit cost now, and those it replaced ({@see ReadReceiptCostHistory}). */
final readonly class ReceiptCostHistory
{
    /**
     * @param numeric-string|null $unitCost none when the product had no cost to value it at
     * @param bool                $typed    whether somebody typed it, the stock's average having been taken otherwise
     * @param string|null         $typedBy  who did, none for an account gone since
     * @param list<ReplacedCost>  $replaced the latest first
     */
    public function __construct(public ?string $unitCost, public bool $typed, public ?string $typedBy, public array $replaced)
    {
    }
}
