<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\Payload;

use App\Module\Quotes\Domain\ValueObject\QuoteSearch;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Domain\ValueObject\ListFilters;

/** The one reading of a quotes list's query string, for the list and its status counts. */
final class QuoteSearchReader
{
    /** What the status column shows for a sent quote past its validity, which is not a status the quote holds. */
    public const string EXPIRED = 'expired';
    /** What it shows for an accepted quote on an invoice that still stands, which is not one either. */
    public const string INVOICED = 'invoiced';

    /**
     * @param array<array-key, mixed>     $parameters the query string
     * @param array<string, 'asc'|'desc'> $order      what the caller read of `order[…]`
     *
     * @throws InvalidFilter
     */
    public static function read(array $parameters, ?string $text, array $order): QuoteSearch
    {
        $filters = new ListFilters($parameters);
        $statuses = $filters->choices('status', [...array_column(QuoteStatus::cases(), 'value'), self::EXPIRED, self::INVOICED]);
        $issueDate = $filters->dateRange('issueDate');

        return new QuoteSearch(
            $text,
            \array_map(QuoteStatus::from(...), array_values(array_diff($statuses, [self::EXPIRED, self::INVOICED]))),
            $filters->uuids('customerId'),
            $order,
            $issueDate->isOpen() ? null : $issueDate,
            expired: \in_array(self::EXPIRED, $statuses, true),
            invoiced: \in_array(self::INVOICED, $statuses, true),
        );
    }
}
