<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\ShortSales;

/**
 * A sale the stock refused under its locks for what some of its lines name, such as a lot that cannot hand over what
 * the line says: each document's module answers it on those lines' fields, and nothing of the sale is kept.
 */
final class LinesRefused extends \DomainException
{
    public const string LOT_NOT_HERE = 'lot_not_here';
    public const string LOT_EXPIRED = 'lot_expired';

    /** @param non-empty-list<RefusedLine> $lines */
    public function __construct(public readonly array $lines)
    {
        parent::__construct('The stock refuses what these lines name.');
    }
}
