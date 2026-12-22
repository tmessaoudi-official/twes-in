<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Identity\Application\Mfa\Passkey\RemovePasskey;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer i removes the passkey `passkeys[i]` of `user`, its proof just given, and stays a moment before it commits, so the
 * other decides while this one's removal is not yet seen.
 */
final class RemoveOnePasskey implements RaceStep
{
    private const int LINGER_US = 500_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $userId = Uuid::fromString(Rows::text($arguments['user'] ?? null));
        RacerContext::provedAgain($container, $userId);
        $container->get(Transactions::class)->run(static function () use ($container, $index, $arguments, $userId): void {
            $container->get(RemovePasskey::class)->handle($userId, Uuid::fromString(RacerContext::mine($arguments, 'passkeys', $index)));
            usleep(self::LINGER_US);
        });

        return null;
    }
}
