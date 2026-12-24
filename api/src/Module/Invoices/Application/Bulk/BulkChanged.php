<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Bulk;

/**
 * What a bulk action was sent no longer matches what the API would do now: an invoice was paid, credited or changed
 * since the person saw the preview. Nothing is done; the screen says which and why, checks again and shows the new
 * preview.
 */
final class BulkChanged extends \RuntimeException
{
    /**
     * @param string                    $reason a stable code the screen says in its own words, the English message being for logs
     * @param array<string, string|int> $params that text's parameters: the invoice's `reference`, the `amount` it owes now
     */
    public function __construct(string $message, public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
