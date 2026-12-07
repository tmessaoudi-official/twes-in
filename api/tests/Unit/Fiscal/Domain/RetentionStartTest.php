<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Domain;

use App\Fiscal\Domain\ValueObject\RetentionStart;
use App\Tenancy\Application\Closing\RetentionSettings;
use PHPUnit\Framework\TestCase;

/**
 * Retention is never shorter than the law: whatever start a preset names and however many years the platform adds, a
 * company closed on a day is kept at least until 31 December of that year plus its preset's years (docs/fiscal/FR.md
 * and TN.md § 1a), the floor today's start gives.
 */
final class RetentionStartTest extends TestCase
{
    public function testTodaysStartKeepsUntilTheEndOfTheClosingYearPlusThePresetsYears(): void
    {
        self::assertSame('2036-12-31', RetentionStart::ClosingYearEnd->lastDay(new \DateTimeImmutable('2026-01-01'), 10, 0)->format('Y-m-d'));
        self::assertSame('2036-12-31', RetentionStart::ClosingYearEnd->lastDay(new \DateTimeImmutable('2026-12-31'), 10, 0)->format('Y-m-d'));
    }

    public function testTheExtraYearsLengthenIt(): void
    {
        self::assertSame('2041-12-31', RetentionStart::ClosingYearEnd->lastDay(new \DateTimeImmutable('2026-06-15'), 10, 5)->format('Y-m-d'));
    }

    public function testNoStartAndNoExtraYearsKeepsLessThanTheLaw(): void
    {
        foreach (RetentionStart::cases() as $start) {
            foreach (['2026-01-01', '2026-06-15', '2026-12-31'] as $closedOn) {
                foreach ([1, 6, 10, 30] as $years) {
                    $floor = \sprintf('%04d-12-31', 2026 + $years);
                    for ($extra = 0; $extra <= RetentionSettings::MAX_EXTRA_YEARS; ++$extra) {
                        $last = $start->lastDay(new \DateTimeImmutable($closedOn), $years, $extra)->format('Y-m-d');
                        self::assertGreaterThanOrEqual($floor, $last, "$start->value, closed $closedOn, $years years, $extra more");
                    }
                }
            }
        }
    }
}
