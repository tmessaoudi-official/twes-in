<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Application\Session\ManageSessions;
use App\Identity\Domain\Model\User;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The reads a page sends together right after a sign-in each find the session unrecorded, and each records it: the one
 * that comes second goes on with the record the first made, and is never refused for it.
 */
final class SessionRecordedOnceTest extends ApiTestCase
{
    public function testTheSecondOfTwoFirstRequestsGoesOnWithTheRecordTheFirstMade(): void
    {
        $user = $this->createUser('someone@twes.local', 'password-1234');
        $acme = Uuid::v7();
        $globex = Uuid::v7();

        // Both read « none recorded » before either wrote.
        $this->sessions()->seen($user->getId(), 'session-a', null, 'Firefox', '203.0.113.7', [$acme]);
        $this->sessions()->seen($user->getId(), 'session-a', null, 'Firefox', '203.0.113.7', [$acme, $globex]);

        self::assertTrue($this->em()->isOpen(), 'the request goes on with its own unit of work');
        self::assertSame(1, $this->recordsOf($user));
        $record = $this->sessions()->recorded('session-a');
        self::assertNotNull($record);
        $this->em()->refresh($record);
        self::assertSame('Firefox', $record->getDevice());
        self::assertTrue($record->hasEntered($acme));
        self::assertTrue($record->hasEntered($globex), 'what the second had to note is noted on the record of the first');
    }

    /** Two tabs entering a company each at the same moment: the later write keeps what the earlier one noted. */
    public function testACompanyEnteredBesideAnotherRequestsIsKeptWithIt(): void
    {
        $user = $this->createUser('someone@twes.local', 'password-1234');
        $this->sessions()->seen($user->getId(), 'session-a', null, 'Firefox', '203.0.113.7');
        $read = $this->sessions()->recorded('session-a');
        self::assertNotNull($read);
        $acme = Uuid::v7();
        $globex = Uuid::v7();
        // The other tab's request, stored since this one read the record.
        $this->em()->getConnection()->executeStatement('UPDATE user_session SET companies = ? WHERE id = ?', [json_encode([$acme->toRfc4122()], \JSON_THROW_ON_ERROR), $read->getId()->toRfc4122()]);

        // It enters the other tab's company too, which its own reading does not know was noted.
        $this->sessions()->seen($user->getId(), 'session-a', $read, 'Firefox', '203.0.113.7', [$acme, $globex]);

        $this->em()->refresh($read);
        self::assertSame([$acme->toRfc4122(), $globex->toRfc4122()], $read->getCompanies());

        // Sent again, it notes nothing twice.
        $this->sessions()->seen($user->getId(), 'session-a', $read, 'Firefox', '203.0.113.7', [$globex, $acme]);
        $this->em()->refresh($read);
        self::assertSame([$acme->toRfc4122(), $globex->toRfc4122()], $read->getCompanies());
    }

    /** Ended from another device between the two: the second request does not bring it back. */
    public function testARecordEndedMeanwhileIsLeftEnded(): void
    {
        $user = $this->createUser('someone@twes.local', 'password-1234');
        $this->sessions()->seen($user->getId(), 'session-a', null, 'Firefox', '203.0.113.7');
        $record = $this->sessions()->recorded('session-a');
        self::assertNotNull($record);
        self::assertTrue($this->sessions()->end($user, $record->getId(), 'session-b'));

        $globex = Uuid::v7();
        $this->sessions()->seen($user->getId(), 'session-a', null, 'Firefox', '203.0.113.7', [$globex]);

        $this->em()->refresh($record);
        self::assertTrue($record->isRevoked());
        self::assertFalse($record->hasEntered($globex));
        self::assertSame(1, $this->recordsOf($user));
    }

    private function sessions(): ManageSessions
    {
        return static::getContainer()->get(ManageSessions::class);
    }

    private function recordsOf(User $user): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM user_session WHERE user_id = ?', [$user->getId()->toRfc4122()]));
    }
}
