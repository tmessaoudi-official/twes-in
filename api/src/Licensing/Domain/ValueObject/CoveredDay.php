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
    /**
     * The last day covered time may reach, for whoever means « without end ». The database keeps a year of five digits
     * and Doctrine reads back four: covered to year 10000, a subscription is never read again, by the screens that would
     * correct it either.
     */
    public const string LAST = '2999-12-31';

    private function __construct()
    {
    }

    /** The last second of the day this moment falls on in the zone, given back in the zone the moment came in. */
    public static function endOf(\DateTimeImmutable $moment, \DateTimeZone $zone): \DateTimeImmutable
    {
        return $moment->setTimezone($zone)->setTime(0, 0)->modify('+1 day')->modify('-1 second')->setTimezone($moment->getTimezone());
    }

    /** Whether a moment falls, in the zone, after the last day covered time may reach. */
    public static function isPastTheLast(\DateTimeImmutable $moment, \DateTimeZone $zone): bool
    {
        // Compared as a number first: past the year 9999 a day written out no longer sorts as text.
        return (int) $moment->setTimezone($zone)->format('Y') > (int) substr(self::LAST, 0, 4);
    }
}
