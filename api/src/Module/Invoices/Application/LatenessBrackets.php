<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

/**
 * Where lateness is cut, in days past the due day: what is not due yet, one bracket up to each bound in order, and the
 * open one past the last. The aged balance and the home's overdue bar both read it, each from its own three company
 * settings (AgedBalanceSettings); bounds are read in order whatever order they were set in, so two equal bounds make one
 * bracket fewer rather than an empty one. Each bracket carries the days its heading says.
 */
final readonly class LatenessBrackets
{
    /** @param list<array{key: string, low: ?int, high: ?int, params: array<string, int>}> $brackets */
    private function __construct(public array $brackets)
    {
    }

    /** @param list<int> $bounds */
    public static function of(array $bounds): self
    {
        $bounds = array_values(array_unique($bounds));
        sort($bounds);
        $brackets = [['key' => 'not_due', 'low' => null, 'high' => 0, 'params' => []]];
        $low = 0;
        foreach ($bounds as $index => $high) {
            $brackets[] = ['key' => 'late_'.($index + 1), 'low' => $low, 'high' => $high, 'params' => ['from' => $low + 1, 'to' => $high]];
            $low = $high;
        }
        $brackets[] = ['key' => 'late_last', 'low' => $low, 'high' => null, 'params' => ['after' => $low]];

        return new self($brackets);
    }

    /** The bracket of an amount this many days late, negative when its day is still to come; never late without a day. */
    public function bracketOf(?int $daysLate): string
    {
        foreach ($this->brackets as $bracket) {
            if (null === $bracket['high'] || ($daysLate ?? 0) <= $bracket['high']) {
                return $bracket['key'];
            }
        }

        throw new \LogicException('The last bracket has no bound.');
    }
}
