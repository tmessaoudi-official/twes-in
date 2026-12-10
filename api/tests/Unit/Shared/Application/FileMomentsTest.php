<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application;

use App\Shared\Application\Spreadsheet\FileMoments;
use PHPUnit\Framework\TestCase;

final class FileMomentsTest extends TestCase
{
    public function testAMomentIsWrittenOnTheCompanysClockWithItsZoneNamed(): void
    {
        $tunis = FileMoments::local(new \DateTimeZone('Africa/Tunis'));

        self::assertSame('2026-11-06 21:40:00 CET', $tunis->written(new \DateTimeImmutable('2026-11-06T20:40:00+00:00')));
    }

    public function testTheHourTheClocksGoBackIsWrittenTwiceApart(): void
    {
        $paris = FileMoments::local(new \DateTimeZone('Europe/Paris'));

        // Half past two happens twice on 25 October 2026 in Paris: the zone named tells the two apart.
        self::assertSame(
            ['2026-10-25 02:30:00 CEST', '2026-10-25 02:30:00 CET'],
            [$paris->written(new \DateTimeImmutable('2026-10-25T00:30:00+00:00')), $paris->written(new \DateTimeImmutable('2026-10-25T01:30:00+00:00'))],
        );
    }

    public function testAProgramIsWrittenIso8601WithTheCompanysOffset(): void
    {
        $paris = FileMoments::iso8601(new \DateTimeZone('Europe/Paris'));

        self::assertSame(
            ['2026-10-25T02:30:00+02:00', '2026-10-25T02:30:00+01:00'],
            [$paris->written(new \DateTimeImmutable('2026-10-25T00:30:00+00:00')), $paris->written(new \DateTimeImmutable('2026-10-25T01:30:00+00:00'))],
        );
    }
}
