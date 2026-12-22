<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Demo;

use App\Demo\Infrastructure\Dataset\Timeline;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;

/** A demo's records are dated when a shop would have written them, and never later than the moment it is built. */
final class TimelineTest extends TestCase
{
    public function testNoStepHappensAfterTheMomentTheDemoIsBuilt(): void
    {
        self::assertSame(
            ['the month before 2026-09-12 10:00', 'yesterday 2026-10-11 10:00', 'today 2026-10-12 01:00', 'today, after it 2026-10-12 01:00'],
            $this->moments('2026-10-12T01:00:00+01:00'),
        );
    }

    /** Once the working hour has gone by, today's steps are dated at it, as every other day's are. */
    public function testTodaysStepsAreDatedAtTheWorkingHourOnceItHasPassed(): void
    {
        self::assertSame(
            ['the month before 2026-09-12 10:00', 'yesterday 2026-10-11 10:00', 'today 2026-10-12 10:00', 'today, after it 2026-10-12 10:00'],
            $this->moments('2026-10-12T18:30:00+01:00'),
        );
    }

    /** @return list<string> each step and the clock it read, in the order they ran */
    private function moments(string $now): array
    {
        $before = Clock::get();
        $ran = [];
        $timeline = new Timeline(new \DateTimeImmutable($now), static function (): void {});
        foreach (['today' => 0, 'yesterday' => -1, 'today, after it' => 0, 'the month before' => -30] as $step => $days) {
            $timeline->at($days, static function () use (&$ran, $step): void {
                $ran[] = $step.' '.Clock::get()->now()->format('Y-m-d H:i');
            });
        }
        try {
            $timeline->run();
        } finally {
            Clock::set($before);
        }

        return $ran;
    }
}
