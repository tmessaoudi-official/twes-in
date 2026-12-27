<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

/** A unit cost a receipt had until somebody put it right. */
final readonly class ReplacedCost
{
    /**
     * @param numeric-string|null $unitCost   none when the receipt had none yet
     * @param string|null         $typedBy    who had typed it, none when nobody had or the account is gone
     * @param string|null         $replacedBy who put it right, none for an account gone since
     */
    public function __construct(public ?string $unitCost, public ?string $typedBy, public ?string $replacedBy, public \DateTimeImmutable $at)
    {
    }
}
