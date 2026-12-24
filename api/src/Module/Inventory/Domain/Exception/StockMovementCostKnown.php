<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Exception;

/** A movement whose cost was not left to a cost reader, or taken back since, takes none: what it is worth is known. */
final class StockMovementCostKnown extends \DomainException
{
    /** @param string $reason a stable code the screen says in its own words, the English message being for logs */
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
