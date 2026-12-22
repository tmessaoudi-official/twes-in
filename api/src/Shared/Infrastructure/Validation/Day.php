<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use Symfony\Component\Validator\Constraints\Date;

/**
 * A day where giving one is optional, written YYYY-MM-DD: null gives none, and anything else is a day `WrittenDay` reads,
 * the one canon of a body and of an address alike. Symfony's own `Date` lets an empty string through for `NotBlank` to
 * refuse, which an optional field never carries, and PHP reads an empty string as now: today was recorded for a day
 * nobody gave.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Day extends Date
{
    /**
     * @param list<string>|null         $groups
     * @param array<string, mixed>|null $payload
     */
    public function __construct(?array $groups = null, ?array $payload = null)
    {
        parent::__construct(groups: $groups, payload: $payload);
    }
}
