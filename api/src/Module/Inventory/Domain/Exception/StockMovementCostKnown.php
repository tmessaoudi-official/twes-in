<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Exception;

/** A receipt takes no cost as it is asked: what it is worth is known already, was put right meanwhile, or left with it. */
final class StockMovementCostKnown extends \DomainException
{
    /**
     * @param string                $reason a stable code the screen says in its own words, the English message being for logs
     * @param array<string, string> $params
     */
    public function __construct(string $message, public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
