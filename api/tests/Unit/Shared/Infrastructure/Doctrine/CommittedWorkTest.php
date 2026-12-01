<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\CommittedWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a request's units of work came to: whether any committed (then sending it again could make something twice), and
 * whether its last ended on a commit with nothing begun since (then its work was made, as a record kept apart before it,
 * a failed sign-in counted, never is once the work's own unit failed after it).
 */
#[CoversClass(CommittedWork::class)]
final class CommittedWorkTest extends TestCase
{
    /** @return iterable<string, array{list<'begin'|'commit'|'rollBack'>, bool, bool}> the steps, any(), endedOnACommit() */
    public static function sequences(): iterable
    {
        yield 'nothing begun' => [[], false, false];
        yield 'one unit committed' => [['begin', 'commit'], true, true];
        yield 'one unit rolled back' => [['begin', 'rollBack'], false, false];
        yield 'a unit committed, then another begun and never ended' => [['begin', 'commit', 'begin'], true, false];
        yield 'a unit committed, then another rolled back' => [['begin', 'commit', 'begin', 'rollBack'], true, false];
        yield 'a unit rolled back, then another committed' => [['begin', 'rollBack', 'begin', 'commit'], true, true];
        yield 'a nested unit committed inside one still open' => [['begin', 'begin', 'commit'], false, false];
        yield 'a nested unit inside one committed' => [['begin', 'begin', 'commit', 'commit'], true, true];
    }

    /** @param list<'begin'|'commit'|'rollBack'> $steps */
    #[DataProvider('sequences')]
    public function testWhatTheUnitsCameTo(array $steps, bool $any, bool $endedOnACommit): void
    {
        $work = new CommittedWork();
        foreach ($steps as $step) {
            match ($step) {
                'begin' => $work->begin(),
                'commit' => $work->commit(),
                'rollBack' => $work->rollBack(),
            };
        }

        self::assertSame([$any, $endedOnACommit], [$work->any(), $work->endedOnACommit()]);
    }

    public function testAResetForgetsBoth(): void
    {
        $work = new CommittedWork();
        $work->begin();
        $work->commit();

        $work->reset();

        self::assertSame([false, false], [$work->any(), $work->endedOnACommit()]);
    }
}
