<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Identity\Infrastructure\Security\UserProvider;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryUsers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** A sign-in hashes its password anew when the parameters moved on: the same password, never one replaced meanwhile. */
final class UserProviderUpgradeTest extends TestCase
{
    private User $user;
    private UserProvider $provider;

    protected function setUp(): void
    {
        $this->user = new User(Email::fromString('someone@example.test'), 'Someone', 'fr', new \DateTimeImmutable('2026-09-01'));
        $this->user->setPasswordHash('compared', new \DateTimeImmutable('2026-09-01'));
        $users = new InMemoryUsers();
        $users->save($this->user);
        $this->provider = new UserProvider($users, new MockClock('2026-10-02 12:00:00'), new FakeTransactions());
    }

    public function testTheHashJustComparedIsReplacedByItsNewerForm(): void
    {
        $this->provider->upgradePassword(SecurityUser::of($this->user), 'compared-with-newer-parameters');

        self::assertSame('compared-with-newer-parameters', $this->user->getPasswordHash());
    }

    public function testAPasswordChangedSinceItWasComparedStands(): void
    {
        $signingIn = SecurityUser::of($this->user);
        $this->user->setPasswordHash('chosen-meanwhile', new \DateTimeImmutable('2026-10-02'));

        $this->provider->upgradePassword($signingIn, 'compared-with-newer-parameters');

        self::assertSame('chosen-meanwhile', $this->user->getPasswordHash());
    }
}
