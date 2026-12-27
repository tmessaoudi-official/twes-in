<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Domain\Calculation;

/**
 * The ways a document's figures may be rounded, by the name a preset gives them. Half-up, a tie going away from zero,
 * is the only one the calculator computes with, so it is the only one a preset may name: another is a case here, its
 * vectors, and the calculator reading it, never a value a file could name while every figure stays half-up.
 */
enum RoundingRule: string
{
    case HalfUp = 'half_up';

    public function mode(): \RoundingMode
    {
        return match ($this) {
            self::HalfUp => \RoundingMode::HalfAwayFromZero,
        };
    }
}
