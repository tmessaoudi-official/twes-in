<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Spreadsheet;

/**
 * How a file writes a moment, one way for every export. A person reads the company's own clock with its zone named, so
 * the hour the clocks go back is written twice apart; a program fed the file reads ISO 8601 with the company's offset.
 */
final readonly class FileMoments
{
    public const string LOCAL = 'local';
    public const string ISO8601 = 'iso8601';

    private function __construct(
        private \DateTimeZone $zone,
        private string $format,
    ) {
    }

    public static function local(\DateTimeZone $zone): self
    {
        return new self($zone, 'Y-m-d H:i:s T');
    }

    public static function iso8601(\DateTimeZone $zone): self
    {
        return new self($zone, \DATE_ATOM);
    }

    /** The way the company chose, one of `LOCAL` or `ISO8601`; any other reads as the default, the company's clock. */
    public static function chosen(string $way, \DateTimeZone $zone): self
    {
        return self::ISO8601 === $way ? self::iso8601($zone) : self::local($zone);
    }

    public function written(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone($this->zone)->format($this->format);
    }
}
