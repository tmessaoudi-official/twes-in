<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/** Which page of a list is wanted, numbered from 1, and how many rows a page holds (docs/SPEC.md § 7, lists at scale). */
final readonly class PageRequest
{
    public function __construct(public int $page, public int $size)
    {
        if ($page < 1 || $size < 1) {
            throw new \InvalidArgumentException('A page is numbered from 1 and holds at least one row.');
        }
        // Past this the rows to skip are more than an integer holds, and PHP would hand the database a float.
        if ($page > intdiv(\PHP_INT_MAX, $size)) {
            throw new \InvalidArgumentException('No list has that many pages.');
        }
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->size;
    }
}
