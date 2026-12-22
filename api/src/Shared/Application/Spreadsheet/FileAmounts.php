<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Spreadsheet;

/**
 * How a file writes an amount, one way for every export: at its currency's decimals, so a column of euros reads 12.50
 * and a column of dinars 12.500 whatever the database kept. A file says what was stored, so a figure finer than its
 * currency is written whole, never rounded: only zeros beyond the currency's decimals are dropped.
 */
final readonly class FileAmounts
{
    public function __construct(
        private int $scale,
    ) {
        if ($scale < 0) {
            throw new \LogicException('A currency has no negative number of decimals.');
        }
    }

    /** The amount as stored, a decimal string; none, null or empty, is an empty cell. */
    public function written(?string $stored): string
    {
        if (null === $stored || '' === $stored) {
            return '';
        }
        if (1 !== preg_match('/^(-?)(\d+)(?:\.(\d*))?$/D', $stored, $parts)) {
            throw new \LogicException(\sprintf('An amount is stored as a decimal string, not "%s".', $stored));
        }
        $whole = ltrim($parts[2], '0');
        $whole = '' === $whole ? '0' : $whole;
        $decimals = rtrim($parts[3] ?? '', '0');
        $decimals = str_pad($decimals, $this->scale, '0');
        $zero = '0' === $whole && '' === trim($decimals, '0');
        $sign = $zero ? '' : $parts[1];

        return $sign.$whole.('' === $decimals ? '' : '.'.$decimals);
    }

    /** The currency's zero, what a row with no tax says. */
    public function zero(): string
    {
        return $this->written('0');
    }
}
