<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\ShortSales;

/** One line of a sale the stock refused: its index on the document, the field at fault, and the words the screen reads. */
final readonly class RefusedLine
{
    /** @param array<string, string|int> $params */
    public function __construct(
        public int $index,
        public string $field,
        public string $message,
        public string $reason,
        public array $params,
    ) {
    }
}
