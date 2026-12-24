<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Doctrine;

/**
 * What a line counts for in its document's net, written once for the home's margin and the sales reports, on the aliases
 * `i` and `l`. A line's own net comes before the document's discount when prices were typed without tax and after it
 * when typed with tax, so each line takes its share of the document's net: the discount is then taken once, whichever way
 * it was typed. A line giving a deposit back counts for what it gives back, as the calculator charges it: that deposit
 * was worked out on figures already discounted, so the discount is shared among the other lines alone.
 */
final class LineNet
{
    public const string SHARE = 'CASE WHEN l.deducts_invoice_id IS NOT NULL OR '.self::CHARGED.' = 0 THEN l.line_net
                     ELSE l.line_net * (i.total_net - '.self::GIVEN_BACK.') / '.self::CHARGED.' END';

    /** What its other lines come to, before the document's discount when prices were typed without tax. */
    private const string CHARGED = 'SUM(l.line_net) FILTER (WHERE l.deducts_invoice_id IS NULL) OVER (PARTITION BY i.id)';

    /** What its lines give back of deposits, below zero on an invoice. */
    private const string GIVEN_BACK = 'COALESCE(SUM(l.line_net) FILTER (WHERE l.deducts_invoice_id IS NOT NULL) OVER (PARTITION BY i.id), 0)';
}
