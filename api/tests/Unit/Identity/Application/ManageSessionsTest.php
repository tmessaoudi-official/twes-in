<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Session\ManageSessions;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemorySessions;
use App\Tests\Support\InMemoryUsers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ManageSessionsTest extends TestCase
{
    private InMemorySessions $sessions;
    private InMemoryUsers $users;
    private FakeTransactions $transactions;
    private InMemoryAuditTrail $audit;
    private MockClock $clock;
    private User $user;

    protected function setUp(): void
    {
        $this->sessions = new InMemorySessions();
        $this->transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($this->transactions);
        $this->clock = new MockClock('2026-10-02 12:00:00');
        $this->user = new User(Email::fromString('someone@example.test'), 'Someone', 'fr', new \DateTimeImmutable());
        $this->users = new InMemoryUsers();
        $this->users->save($this->user);
    }

    private function manage(string $touchEvery = 'PT5M'): ManageSessions
    {
        return new ManageSessions($this->sessions, $this->users, $this->audit, $this->transactions, $this->clock, 28800, $touchEvery);
    }

    public function testTheFirstRequestOfASessionRecordsItWithItsDevice(): void
    {
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox on Linux', '203.0.113.7');

        self::assertCount(1, $this->sessions->all);
        self::assertSame('Firefox on Linux', $this->sessions->all[0]->getDevice());
        self::assertSame('203.0.113.7', $this->sessions->all[0]->getAddress());
    }

    public function testASessionIsNotWrittenAgainWithinFiveMinutesButIsAfter(): void
    {
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        $first = $this->sessions->all[0]->getLastSeenAt();

        $this->clock->modify('+4 minutes');
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        self::assertEquals($first, $this->sessions->all[0]->getLastSeenAt(), 'a request a minute later writes nothing');

        $this->clock->modify('+2 minutes');
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        self::assertGreaterThan($first, $this->sessions->all[0]->getLastSeenAt());
        self::assertCount(1, $this->sessions->all);
    }

    /**
     * A company the sign-in proved itself for is noted on its record, written at once rather than at the next touch, and
     * kept once the proof lapses; a request entering nothing new writes nothing.
     */
    public function testTheCompaniesASessionEntersAreNotedAsTheyAreEnteredAndKept(): void
    {
        $acme = Uuid::v7();
        $globex = Uuid::v7();
        $this->manage()->seen($this->user->getId(), 'session-a', null, 'Firefox', '203.0.113.7', [$acme]);
        $session = $this->sessions->all[0];
        self::assertTrue($session->hasEntered($acme));
        self::assertFalse($session->hasEntered($globex));
        $saves = $this->sessions->saves;

        $this->clock->modify('+1 minute');
        $this->manage()->seen($this->user->getId(), 'session-a', $session, 'Firefox', '203.0.113.7', [$acme]);
        self::assertSame($saves, $this->sessions->saves, 'nothing new entered, nothing written');

        $this->manage()->seen($this->user->getId(), 'session-a', $session, 'Firefox', '203.0.113.7', [$acme, $globex]);
        self::assertSame($saves + 1, $this->sessions->saves, 'a company entered is written at once');
        self::assertTrue($session->hasEntered($globex));

        $this->manage()->seen($this->user->getId(), 'session-a', $session, 'Firefox', '203.0.113.7', []);
        self::assertTrue($session->hasEntered($acme), 'a lapsed proof does not unmake what it reached');
    }

    /** The operator's app.session.touch_every: how closely a record knows its session's last use. */
    public function testASessionIsWrittenAgainAsOftenAsTheOperatorSets(): void
    {
        $this->manage('PT1M')->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        $first = $this->sessions->all[0]->getLastSeenAt();

        $this->clock->modify('+2 minutes');
        $this->manage('PT1M')->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');

        self::assertGreaterThan($first, $this->sessions->all[0]->getLastSeenAt(), 'two minutes past a one-minute precision is written');
    }

    public function testAnEndedSessionStaysEndedAndIsNotedNoMore(): void
    {
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        $id = $this->sessions->all[0]->getId();

        $this->manage()->end($this->user, $id, 'session-b');

        $lastSeen = $this->sessions->all[0]->getLastSeenAt();
        $saves = $this->sessions->saves;
        $this->clock->modify('+10 minutes');
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        self::assertSame($saves, $this->sessions->saves, 'a request bringing it back writes nothing');
        self::assertEquals($lastSeen, $this->sessions->all[0]->getLastSeenAt());
        self::assertTrue($this->manage()->recorded('session-a')?->isRevoked());
        self::assertNull($this->manage()->recorded('never-seen'));
        self::assertSame(['auth.session_ended'], \array_map(static fn ($entry): string => $entry->action, $this->audit->entries));
        // Audit 2026-10-06, D-3: an audit row is read by people and names what changed, never the values; the device and
        // the address stay on the session itself, which the entry names by its id.
        self::assertSame(['session' => $id->toRfc4122()], $this->audit->entries[0]->changes);
    }

    public function testAPersonCannotEndTheSessionTheyAreUsingOrSomeoneElses(): void
    {
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Firefox', '203.0.113.7');
        $id = $this->sessions->all[0]->getId();

        self::assertFalse($this->manage()->end($this->user, $id, 'session-a'), 'ending this one is signing out');

        $other = new User(Email::fromString('other@example.test'), 'Other', 'fr', new \DateTimeImmutable());
        self::assertFalse($this->manage()->end($other, $id, 'session-z'), 'another account\'s session is not found');
        self::assertFalse($this->sessions->all[0]->isRevoked());
    }

    public function testEndingTheOthersKeepsTheCurrentOne(): void
    {
        foreach (['session-a', 'session-b', 'session-c'] as $id) {
            $this->manage()->seen($this->user->getId(), $id, $this->sessions->ofSessionId($id), 'Device '.$id, '203.0.113.7');
        }

        $ended = $this->manage()->endOthers($this->user, 'session-b');

        self::assertSame(2, $ended);
        self::assertSame(
            ['session-a' => true, 'session-b' => false, 'session-c' => true],
            \array_map(fn (string $id): ?bool => $this->sessions->ofSessionId($id)?->isRevoked(), ['session-a' => 'session-a', 'session-b' => 'session-b', 'session-c' => 'session-c']),
        );
        self::assertSame(['auth.sessions_ended'], array_values(array_unique(\array_map(static fn ($entry): string => $entry->action, $this->audit->entries))));
    }

    public function testTheListShowsLiveSessionsOnlyAndMarksTheCurrentOne(): void
    {
        $this->manage()->seen($this->user->getId(), 'session-a', $this->sessions->ofSessionId('session-a'), 'Old', '203.0.113.7');
        $this->clock->modify('+9 hours'); // past the absolute limit of eight
        $this->manage()->seen($this->user->getId(), 'session-b', $this->sessions->ofSessionId('session-b'), 'Now', '203.0.113.8');

        $list = $this->manage()->listFor($this->user, 'session-b');

        self::assertCount(1, $list);
        self::assertSame('Now', $list[0]->session->getDevice());
        self::assertTrue($list[0]->current);
    }
}
