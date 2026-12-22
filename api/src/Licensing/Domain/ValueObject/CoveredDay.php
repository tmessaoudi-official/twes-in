<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\ValueObject;

/**
 * The end of a covered day: its last second in the company's zone. Covered time is said by its last day, so it is held
 * to the whole of it, whoever sets it: an operator typing that day, or a payment confirmed at some hour of another.
 */
final readonly class CoveredDay
{
    private function __construct()
    {
    }

    /** The last second of the day this moment falls on in the zone, given back in the zone the moment came in. */
    public static function endOf(\DateTimeImmutable $moment, \DateTimeZone $zone): \DateTimeImmutable
    {
        return $moment->setTimezone($zone)->setTime(0, 0)->modify('+1 day')->modify('-1 second')->setTimezone($moment->getTimezone());
    }
}
