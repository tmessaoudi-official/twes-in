<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\ApiPlatform\Payload;

use App\Module\Purchases\Domain\ValueObject\PurchaseOrderSearch;
use App\Module\Purchases\Domain\ValueObject\PurchaseOrderStatus;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Domain\ValueObject\ListFilters;

/** The one reading of an orders list's query string, for the list and its status counts, so both are narrowed alike. */
final class PurchaseOrderSearchReader
{
    /** What the status column shows for an order still awaited past its expected day, which is not a status it holds. */
    public const string LATE = 'late';

    /**
     * @param array<array-key, mixed>     $parameters the query string
     * @param array<string, 'asc'|'desc'> $order      what the caller read of `order[…]`
     *
     * @throws InvalidFilter
     */
    public static function read(array $parameters, ?string $text, array $order): PurchaseOrderSearch
    {
        $filters = new ListFilters($parameters);
        $statuses = $filters->choices('status', [...array_column(PurchaseOrderStatus::cases(), 'value'), self::LATE]);
        $issueDate = $filters->dateRange('issueDate');
        $expectedOn = $filters->dateRange('expectedOn');

        return new PurchaseOrderSearch(
            $text,
            \array_map(PurchaseOrderStatus::from(...), array_values(array_diff($statuses, [self::LATE]))),
            $filters->uuids('vendorId'),
            $order,
            $issueDate->isOpen() ? null : $issueDate,
            $expectedOn->isOpen() ? null : $expectedOn,
            late: \in_array(self::LATE, $statuses, true),
        );
    }
}
