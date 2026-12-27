<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

/**
 * Something done since stands on what a part did, so it is not taken back and, the undo being all or nothing, nothing
 * of the erasure is: why, and which goods, where, so the owner knows what to look at.
 */
final class ErasureActNotUndone extends \DomainException
{
    /** The goods were counted there since: that count is what is there now. */
    public const string STOCK_COUNTED_SINCE = 'erasure_stock_counted_since';
    /** The product was merged into another since: its stock is that product's. */
    public const string STOCK_PRODUCT_MERGED = 'erasure_stock_product_merged';
    /** The serial number came back into stock since: a piece is in stock once. */
    public const string STOCK_SERIAL_BACK = 'erasure_stock_serial_back';
    /** The books were closed through the day of the erasure since. */
    public const string STOCK_PERIOD_CLOSED = 'erasure_stock_period_closed';

    /**
     * @param self::*               $reason
     * @param array<string, string> $params what the page's sentence names
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $params, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
