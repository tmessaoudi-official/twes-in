<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

/** The invoice that bills a quote whole: a draft has no number and can still be cancelled, an issued one is only credited. */
final readonly class StandingInvoice
{
    public function __construct(public ?string $number)
    {
    }
}
