<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\ValueObject;

/** What a printed note says of its delivery: when the goods came, else the day they are expected, else nothing. */
final readonly class PrintedDelivery
{
    /** What a numbered note keeps, beside its print settings, of the day it expected its goods (`Y-m-d`, null for none). */
    public const string EXPECTED = 'expectedOn';

    public function __construct(public ?\DateTimeImmutable $at, public ?\DateTimeImmutable $expectedOn)
    {
    }
}
