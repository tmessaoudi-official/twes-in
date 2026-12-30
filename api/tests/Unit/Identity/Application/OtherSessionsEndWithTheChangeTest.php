<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Account\AccountChanges;
use App\Identity\Application\Account\Email\ConfirmEmailChange;
use App\Identity\Application\Account\Email\EmailChangeAnswer;
use App\Identity\Application\Mfa\IssueRecoveryCodes;
use App\Identity\Application\Mfa\Totp\ConfirmTotpReplacement;
use App\Identity\Application\PasswordHasher;
use App\Identity\Application\SecretCipher;
use App\Identity\Application\Session\ManageSessions;
use App\Identity\Application\Session\SessionChanges;
use App\Identity\Application\TotpCodes;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserSession;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Domain\Repository\RecoveryCodeRepository;
use App\Identity\Domain\Repository\UserSessionRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryPasswordResets;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\RecordedSecurityNotices;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A change that ends the person's other sessions ends them in its own transaction: kept first and ended after, a process
 * stopped between the two would leave them open with nothing to try again, the code being spent.
 */
final class OtherSessionsEndWithTheChangeTest extends TestCase
{
    private const string NOW = '2026-12-30 12:00:00';

    private FakeTransactions $transactions;
    private InMemoryAuditTrail $audit;
    private InMemoryUsers $users;
    private MockClock $clock;
    private User $user;
    private UserSession $here;
    private UserSession $elsewhere;

    /** @var list<int> how many units had been kept each time a session was ended */
    private array $keptWhenEnded = [];

    protected function setUp(): void
    {
        $this->transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($this->transactions);
        $this->clock = new MockClock(self::NOW);
        $this->user = new User(Email::fromString('someone@example.test'), 'Someone', 'fr', $this->clock->now());
        $this->users = new InMemoryUsers();
        $this->users->save($this->user);
        $this->here = new UserSession($this->user, 'here', 'Firefox', '203.0.113.7', $this->clock->now());
        $this->elsewhere = new UserSession($this->user, 'elsewhere', 'Safari', '203.0.113.8', $this->clock->now());
    }

    public function testANewAddressEndsTheOthersBeforeItIsKept(): void
    {
        $change = new EmailChange($this->user, Email::fromString('new@example.test'), $this->clock->now(), new \DateInterval('PT15M'));
        $change->sendCode('hash:123456');
        $changes = $this->createStub(EmailChangeRepository::class);
        $changes->method('ofAccount')->willReturn($change);
        $hasher = $this->createStub(PasswordHasher::class);
        $hasher->method('verify')->willReturn(true);
        $live = new RecordingLiveChanges();

        $answer = new ConfirmEmailChange($this->users, $changes, new InMemoryPasswordResets(), $hasher, $this->sessions(), new SessionChanges($live), new AccountChanges(new InMemoryMemberships(), $live), new RecordedSecurityNotices(), $this->audit, $this->transactions, $this->clock)
            ->handle($this->user->getId(), '123456', 'here');

        self::assertSame(EmailChangeAnswer::Changed, $answer);
        $this->assertTheOthersEndedWithIt();
    }

    public function testANewAuthenticatorEndsTheOthersBeforeItIsKept(): void
    {
        $this->user->beginTotpEnrolment('old', $this->clock->now());
        $this->user->confirmTotpEnrolment(1, $this->clock->now());
        $this->user->beginTotpReplacement('new', $this->clock->now());
        $totp = $this->createStub(TotpCodes::class);
        $totp->method('verify')->willReturn(2);

        $codes = new ConfirmTotpReplacement($this->users, new IssueRecoveryCodes($this->createStub(RecoveryCodeRepository::class), 10), $totp, $this->createStub(SecretCipher::class), $this->audit, $this->transactions, $this->sessions(), new RecordedSecurityNotices(), $this->clock)
            ->handle($this->user->getId(), '123456', 'here');

        self::assertCount(10, $codes);
        $this->assertTheOthersEndedWithIt();
    }

    private function assertTheOthersEndedWithIt(): void
    {
        self::assertTrue($this->elsewhere->isRevoked());
        self::assertFalse($this->here->isRevoked(), 'the one asking stays');
        self::assertSame([0], $this->keptWhenEnded, 'nothing was kept yet when the other session ended');
    }

    private function sessions(): ManageSessions
    {
        $sessions = $this->createStub(UserSessionRepository::class);
        $sessions->method('seenSince')->willReturn([$this->here, $this->elsewhere]);
        $sessions->method('save')->willReturnCallback(function (): void {
            $this->keptWhenEnded[] = $this->transactions->committed;
        });

        return new ManageSessions($sessions, $this->users, $this->audit, $this->transactions, $this->clock, 28800, 'PT5M');
    }
}
