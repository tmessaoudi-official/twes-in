<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\ValueObject;

/** How the numbers of a format read on one day for one establishment: the text around their sequence, and its padding. */
final readonly class PrintedSequence
{
    public function __construct(public string $before, public int $padding, public string $after)
    {
    }
}
