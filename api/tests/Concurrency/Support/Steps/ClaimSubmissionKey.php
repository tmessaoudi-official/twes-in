<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Submissions\HeldClaim;
use App\Shared\Infrastructure\Submissions\SubmissionClaims;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * One request asking for the `Idempotency-Key` `key` of `account`, as `SubmissionGuard` asks before the work: `won` when
 * it holds the key now, `held` when another request does. The winner stays alive `lingerMs` before it ends, as a request
 * still working does: a claim's holder ending without an answer leaves a claim the next request takes back at once.
 */
final class ClaimSubmissionKey implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        // test-clock: a racer is a process of its own, on its own clock
        $now = new \DateTimeImmutable();
        $held = $container->get(SubmissionClaims::class)->claim(
            new HeldClaim(Uuid::fromString(Rows::text($arguments['account'] ?? null)), Uuid::fromString(Rows::text($arguments['key'] ?? null)), Uuid::v7()),
            Uuid::fromString(Rows::text($arguments['company'] ?? null)),
            'the same body',
            $now,
            $now->modify('-1 hour'),
        );

        if (null !== $held) {
            return 'held';
        }
        $linger = $arguments['lingerMs'] ?? null;
        usleep(1000 * (\is_int($linger) ? $linger : 0));

        return 'won';
    }
}
