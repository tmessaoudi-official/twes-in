<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Application;

/**
 * Where a row's figures lead (every figure opens the documents behind it). A list of
 * the app (`invoices`) narrowed by the query parameters its own address takes, when those say exactly which documents make
 * the figure; with no list, the report's own documents behind the row, when no list can. They are the period asked's, or
 * the period compared's for a row only that one has.
 */
final readonly class ReportDrill
{
    /** @param array<string, string|list<string>> $filters the list's own query parameters */
    public function __construct(public ?string $list = null, public array $filters = [], public bool $compared = false)
    {
        if (null === $list && [] !== $filters) {
            throw new \LogicException('Filters narrow a list; the documents behind a row take none.');
        }
    }

    /** The same place, for a row read from the period compared alone. */
    public function ofThePeriodCompared(): self
    {
        return new self($this->list, $this->filters, true);
    }
}
