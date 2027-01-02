<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Login\PasswordAttempts;
use App\Identity\Application\Login\RecordFailedLogin;
use App\Identity\Application\Password\ChangePassword;
use App\Identity\Application\Password\NewPasswordPolicy;
use App\Identity\Application\Password\NewPasswordRefused;
use App\Identity\Application\PasswordHasher;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Tests\Support\FakeBreachedPasswordCheck;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemorySessions;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\RecordedSecurityNotices;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChangePasswordTest extends TestCase
{
    private const string CURRENT = 'the-current-password';
    private const string NEXT = 'a-brand-new-password';

    private InMemoryUsers $users;
    private InMemoryAuditTrail $audit;
    private FakeTransactions $transactions;
    private User $user;

    protected function setUp(): void
    {
        $this->users = new InMemoryUsers();
        $this->transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($this->transactions);
        $this->user = new User(Email::fromString('someone@example.test'), 'Someone', 'fr', new \DateTimeImmutable());
        $this->user->setPasswordHash('hash:'.self::CURRENT, new \DateTimeImmutable('2026-09-01'));
        $this->users->save($this->user);
    }

    public function testTheNewPasswordReplacesTheOldOneAndEndsEverySession(): void
    {
        $stamp = $this->user->getSecurityStamp();

        $this->change()->handle($this->user->getId(), self::CURRENT, self::NEXT);

        self::assertSame('hash:'.self::NEXT, $this->user->getPasswordHash());
        self::assertNotSame($stamp, $this->user->getSecurityStamp(), 'every session opened with the old password ends');
        self::assertSame(['auth.password_changed'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
    }

    public function testAWrongCurrentPasswordChangesNothingAndIsAudited(): void
    {
        $this->assertRefused(NewPasswordRefused::CURRENT_PASSWORD, fn () => $this->change()->handle($this->user->getId(), 'not-it', self::NEXT));

        self::assertSame('hash:'.self::CURRENT, $this->user->getPasswordHash());
        // The guess also counts toward the account's lockout, which records it as a failed sign-in does (audit D-4).
        self::assertSame(['auth.login_failed', 'auth.password_change_refused'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
        self::assertSame(1, $this->user->getFailedLoginCount());
    }

    public function testAPasswordUnderTwelveCharactersIsRefused(): void
    {
        $this->assertRefused(NewPasswordRefused::TOO_SHORT, fn () => $this->change()->handle($this->user->getId(), self::CURRENT, 'short-one'));
    }

    public function testTheSamePasswordIsNotAChange(): void
    {
        $this->assertRefused(NewPasswordRefused::UNCHANGED, fn () => $this->change()->handle($this->user->getId(), self::CURRENT, self::CURRENT));
    }

    public function testABreachedPasswordIsRefusedAndAnUnreachableServiceIsAuditedButAccepted(): void
    {
        $this->assertRefused(NewPasswordRefused::BREACHED, fn () => $this->change(true)->handle($this->user->getId(), self::CURRENT, self::NEXT));

        $this->change(null)->handle($this->user->getId(), self::CURRENT, self::NEXT);

        self::assertSame('hash:'.self::NEXT, $this->user->getPasswordHash());
        self::assertContains('auth.password_breach_check_skipped', \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
    }

    /** Its owner reset the password while this change was being checked: what was proved here is no longer the password. */
    public function testAPasswordResetMeanwhileStands(): void
    {
        $reset = fn () => $this->user->setPasswordHash('hash:chosen-by-its-owner', new \DateTimeImmutable('2026-10-02'));

        $this->assertRefused(NewPasswordRefused::CURRENT_PASSWORD, fn () => $this->change(meanwhile: $reset)->handle($this->user->getId(), self::CURRENT, self::NEXT));

        self::assertSame('hash:chosen-by-its-owner', $this->user->getPasswordHash());
        self::assertSame(['auth.password_change_refused'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
    }

    private function change(?bool $breached = false, ?\Closure $meanwhile = null): ChangePassword
    {
        $hasher = new class implements PasswordHasher {
            public function hash(string $plainPassword): string
            {
                return 'hash:'.$plainPassword;
            }

            public function verify(string $hash, string $plainPassword): bool
            {
                return 'hash:'.$plainPassword === $hash;
            }
        };

        $clock = new MockClock('2026-10-02 12:00:00');

        return new ChangePassword($this->users, $hasher, new PasswordAttempts($hasher, new RecordFailedLogin($this->users, new \App\Tests\Support\InMemoryAddressLocks(), new \App\Tests\Support\FixedCallerAddress(), $this->audit, new RecordedSecurityNotices(), new \App\Identity\Application\Account\AccountChanges(new \App\Tests\Support\InMemoryMemberships(), new \App\Tests\Support\RecordingLiveChanges()), new \App\Tests\Support\RecordingRealtimeCuts(), $this->transactions, $clock, 5, 50, 'PT15M'), \App\Tests\Support\InMemoryAddressLocks::lockOn($clock), $this->transactions), new NewPasswordPolicy(new FakeBreachedPasswordCheck($breached, $meanwhile)), $this->audit, $this->transactions, $clock, new InMemorySessions(), new RecordedSecurityNotices());
    }

    private function assertRefused(string $reason, callable $act): void
    {
        try {
            $act();
            self::fail('the change was accepted');
        } catch (NewPasswordRefused $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }
}
