<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\ValueObject;

use App\Licensing\Domain\Exception\InvalidSubscription;

/** How long one paid period lasts: a month, six months, three years, fourteen days. */
final readonly class BillingPeriod
{
    public const int MAX_COUNT = 1200;

    public function __construct(
        public int $count,
        public PeriodUnit $unit,
    ) {
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new InvalidSubscription('periodCount', \sprintf('A billing period counts 1 to %d %ss.', self::MAX_COUNT, $unit->value), 'whole_number_between', ['min' => 1, 'max' => self::MAX_COUNT]);
        }
    }

    /**
     * This period repeated a number of times, as a calendar shift (« +3 month »): applied in the company's zone, since a
     * month counted on a UTC instant can end a day short where the company's day already began.
     */
    public function shift(int $times = 1): string
    {
        return \sprintf('+%d %s', $this->count * $times, $this->unit->value);
    }
}
