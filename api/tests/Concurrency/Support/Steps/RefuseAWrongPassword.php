<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Identity\Application\Login\FailedLoginAttempt;
use App\Identity\Application\Login\RecordFailedLogin;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Racer i is refused at the sign-in for a wrong password of `user`, from an address of its own: the account is read as
 * the firewall reads it, the password compared for as long as hashing takes, then the refusal recorded.
 */
final class RefuseAWrongPassword implements RaceStep
{
    /** Longer than the racers are apart once the barrier opens, so each has read the account before any records. */
    private const int COMPARING_US = 300_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $container->get('request_stack')->push(Request::create('/api/auth/login', 'POST', server: ['REMOTE_ADDR' => '198.51.100.'.(1 + $index)]));
        $userId = Uuid::fromString(Rows::text($arguments['user'] ?? null));
        $container->get(UserRepository::class)->ofId($userId);
        usleep(self::COMPARING_US);
        $container->get(RecordFailedLogin::class)->handle(new FailedLoginAttempt($userId, 'BadCredentialsException', wrongCredential: true));

        return null;
    }
}
