<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Exception\InvalidFilter;
use PHPUnit\Framework\TestCase;

/**
 * A filter refused in the worker is kept in its job's report and read back when the file is fetched: what comes back is
 * the refusal as it was, its filter, words, reason and numbers, so the fetch says it as the ask would have.
 */
final class InvalidFilterTest extends TestCase
{
    public function testWhatAJobKeepsReadsBackAsTheRefusalItWas(): void
    {
        $refused = new InvalidFilter('to', 'A file covers 367 days at most.', 'period_longest', ['days' => 367]);

        // Through JSON, as the job's report column keeps it.
        $kept = json_decode(json_encode($refused->report(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($kept);
        /** @var array<string, mixed> $kept */
        $read = InvalidFilter::fromReport($kept);

        self::assertSame(
            ['to', 'A file covers 367 days at most.', 'to: A file covers 367 days at most.', 'period_longest', ['days' => 367]],
            [$read->filter, $read->why, $read->getMessage(), $read->refusal, $read->params],
        );
    }

    /** A job the previous release ended kept the filter and the whole message: its words are read once, not twice. */
    public function testAReportKeptBeforeItsReasonReadsItsWordsOnce(): void
    {
        $read = InvalidFilter::fromReport(['filter' => 'status', 'message' => 'status: "paid-ish" is not one of draft, issued.']);

        self::assertSame(
            ['status', 'status: "paid-ish" is not one of draft, issued.', 'filter_refused', []],
            [$read->filter, $read->getMessage(), $read->refusal, $read->params],
        );
    }

    public function testAReportOfAnotherShapeReadsAsAFilterRefused(): void
    {
        $read = InvalidFilter::fromReport(['filter' => 3, 'why' => ['no'], 'refusal' => null, 'params' => ['days' => 1.5, 2 => 'x', 'ok' => 'yes']]);

        self::assertSame(['', 'filter_refused', ['ok' => 'yes']], [$read->filter, $read->refusal, $read->params]);
    }
}
