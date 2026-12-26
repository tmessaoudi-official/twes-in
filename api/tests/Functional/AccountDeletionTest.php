<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\Account\AccountDeletionMails;
use App\Identity\Application\Account\FinalizeAccountDeletions;
use App\Identity\Domain\Model\User;
use App\Identity\Infrastructure\Scheduler\FinalizeAccountDeletionsEveryNight;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Uid\Uuid;

/**
 * A person deletes their own account (docs/plans/threat-model.plan.md, Decisions Log 2026-10-13 12:22 to 12:39). The
 * account closes at once and its sessions end, a mail says so, and signing in again within the days the platform sets
 * (7 by default) cancels it; after them the nightly run deletes it and takes its address out of the journal. The only
 * owner of a company is refused and told which companies, for they would be left with no one to run them.
 */
final class AccountDeletionTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';
    private const string LEAVING = 'leaving@twes.local';

    private Company $company;
    private User $leaving;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', self::PASSWORD, $this->company);
        $this->leaving = $this->createUser(self::LEAVING, self::PASSWORD, $this->company, ['customer.read'], Role::MEMBER);
    }

    public function testNothingHappensUntilThePersonProvesWhoTheyAreAgain(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertFalse($this->reload($this->leaving)->isDeletionPending());
    }

    #[DataProvider('proofOrNone')]
    public function testTheOnlyOwnerOfACompanyIsRefusedAndToldWhichCompanies(bool $proved): void
    {
        $alone = $this->createCompany('Seule SARL');
        $this->addMembership($this->leaving, $alone, Role::OWNER);
        $shared = $this->createCompany('Partagée SARL');
        $this->createUser('partner@twes.local', self::PASSWORD, $shared);
        $this->em()->persist(new Membership($this->leaving, $shared, $this->em()->getRepository(Role::class)->findOneBy(['company' => $shared]) ?? throw new \LogicException('no owner role'), self::heldNow()));
        $this->em()->flush();
        $this->login(self::LEAVING, self::PASSWORD);
        if ($proved) {
            $this->stepUp(self::PASSWORD);
        }

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $body = $this->json();
        self::assertSame('sole_owner', $this->stringAt($body, 'error'));
        self::assertSame([['id' => $alone->getId()->toRfc4122(), 'name' => 'Seule SARL']], $body['companies'] ?? null);
        self::assertFalse($this->reload($this->leaving)->isDeletionPending());
    }

    #[DataProvider('proofOrNone')]
    public function testAPlatformOperatorIsRefused(bool $proved): void
    {
        $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        $this->login('operator@twes.local', self::PASSWORD);
        if ($proved) {
            $this->stepUp(self::PASSWORD);
        }

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('platform_operator', $this->stringAt($this->json(), 'error'));
    }

    public function testTheOnlyOwnerOfAClosedCompanyMayGo(): void
    {
        $closed = $this->createCompany('Fermée SARL');
        $this->addMembership($this->leaving, $closed, Role::OWNER);
        $this->em()->getConnection()->executeStatement("UPDATE company SET status = 'closed', closed_down_at = ?, retain_until = '2036-12-31' WHERE id = ?", [self::apiNow(), $closed->getId()->toRfc4122()]);
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseIsSuccessful('a closed company needs no one to run it');
    }

    /** Asked for and never opened, waiting or refused: no screen of it opens to hand it over from, so it holds nobody. */
    #[DataProvider('neverOpened')]
    public function testTheOnlyOwnerOfACompanyThePlatformNeverOpenedMayGo(string $status): void
    {
        $asked = $this->createCompany('Demandée SARL');
        $this->addMembership($this->leaving, $asked, Role::OWNER);
        $this->em()->getConnection()->executeStatement('UPDATE company SET status = ?, approved_at = NULL WHERE id = ?', [$status, $asked->getId()->toRfc4122()]);
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseIsSuccessful();
    }

    /** @return iterable<string, array{string}> */
    public static function neverOpened(): iterable
    {
        yield 'waiting for the platform' => [Company::STATUS_PENDING];
        yield 'refused by it' => [Company::STATUS_SUSPENDED];
    }

    public function testTheAccountClosesAtOnceAndAMailSaysWhenItIsFinal(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseIsSuccessful();
        $finalAt = new \DateTimeImmutable($this->stringAt($this->json(), 'finalAt'));
        self::assertEqualsWithDelta(self::heldNow()->modify('+7 days')->getTimestamp(), $finalAt->getTimestamp(), 60);
        self::assertTrue($this->reload($this->leaving)->isDeletionPending());
        self::assertSame(1, $this->journalCount('account.deletion_requested'));
        // Queued with the deletion, sent by the worker.
        $this->deliverQueued();
        $mails = array_values(array_filter(self::getMailerMessages(), static fn ($mail): bool => $mail instanceof MimeEmail));
        self::assertCount(1, $mails);
        self::assertSame(self::LEAVING, $mails[0]->getTo()[0]->getAddress());
        self::assertStringContainsString('7', (string) $mails[0]->getHtmlBody());
        self::assertStringNotContainsString('|', (string) $mails[0]->getHtmlBody(), 'the count chose one of the forms its text gives');

        $this->getJson('/api/auth/me');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, 'the session that asked is over too');
    }

    /**
     * The deletion is stored before its mail is sent: a mail server out of reach then must not turn the answer into a
     * failure after the change was made (the « made, answer lost » the API says of a 500 after a commit). The mail waits
     * for the worker, which tries again until the server is back.
     */
    public function testAMailServerOutOfReachDelaysTheMailNotTheDeletion(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $server = $this->mailServerDown();

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseIsSuccessful('the deletion is made and said so, whatever the mail server does');
        self::assertTrue($this->reload($this->leaving)->isDeletionPending());
        self::assertSame(0, $server->refused, 'the request sends no mail itself');
        try {
            $this->deliverQueued();
            self::fail('the worker could not send it while the server was out of reach');
        } catch (\Throwable $failure) {
            self::assertStringContainsString('smtp:25', $failure->getMessage());
        }
        $server->down = false;
        $mark = self::mailMark();

        $this->deliverQueued();

        $mails = array_values(array_filter(self::mailsSince($mark), static fn ($mail): bool => $mail instanceof MimeEmail));
        self::assertCount(1, $mails, 'kept for the next try, and sent once');
        self::assertSame(self::LEAVING, $mails[0]->getTo()[0]->getAddress());
    }

    public function testTheDeletionsMailIsQueuedWithTheDeletionItself(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->replacePort(AccountDeletionMails::class, new class implements AccountDeletionMails {
            public function queue(Uuid $userId, int $days, \DateTimeImmutable $finalAt): void
            {
                throw new \RuntimeException('The queue cannot be written.');
            }

            public function queueKept(Uuid $userId, array $companies): void
            {
                throw new \LogicException('No deletion is withdrawn here.');
            }
        });

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        // Read from the database: the kernel kept for the case still holds the object the rolled-back request changed.
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT deletion_requested_at FROM "user" WHERE id = ?', [$this->leaving->getId()->toRfc4122()]), 'a mail that cannot be queued takes the deletion back with it');
    }

    public function testADeletionTakenBackBeforeItsMailLeftIsNotAnnounced(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', '/api/auth/account');
        self::assertResponseIsSuccessful();
        // Taken back as a sign-in does, before the worker sends what the deletion queued (no request in between: the
        // test's in-memory queue would be emptied by one, where the worker's database keeps it).
        $user = $this->reload($this->leaving);
        $user->cancelDeletion(self::heldNow());
        $this->em()->flush();
        $mark = self::mailMark();

        $this->deliverQueued();

        self::assertSame([], array_values(array_filter(self::mailsSince($mark), static fn ($mail): bool => $mail instanceof MimeEmail)), 'no mail says an account goes that stays');
    }

    public function testTheMailWritesTheFinalDayInThePersonsOwnOrder(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(userId: $this->leaving->getId()), 'presentation.date-format', SettingLevel::User, 'mdy', $this->leaving->getId());
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseIsSuccessful();
        $finalAt = new \DateTimeImmutable($this->stringAt($this->json(), 'finalAt'));
        $this->deliverQueued();
        $mail = array_values(array_filter(self::getMailerMessages(), static fn ($mail): bool => $mail instanceof MimeEmail))[0] ?? null;
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertStringContainsString($finalAt->format('m/d/Y'), (string) $mail->getHtmlBody());
    }

    public function testSigningInAgainWithinTheDaysCancelsIt(): void
    {
        // Signed in on another browser too, whose session ends with the account's closing.
        $this->login(self::LEAVING, self::PASSWORD);
        $this->getJson('/api/auth/me');
        $this->client->getCookieJar()->clear();
        $this->askToGo();
        $this->client->getCookieJar()->clear();

        $this->login(self::LEAVING, self::PASSWORD);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->reload($this->leaving)->isDeletionPending());
        self::assertSame(1, $this->journalCount('account.deletion_cancelled'));
        $this->getJson('/api/auth/me');
        $this->getJson('/api/auth/sessions');
        self::assertSame([true], array_column($this->jsonList(), 'current'), 'every session opened before the deletion ended with it');
    }

    public function testAWrongPasswordNeitherCancelsItNorSaysSo(): void
    {
        $this->askToGo();

        $this->postJson('/api/auth/login', ['email' => self::LEAVING, 'password' => 'not-the-password']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame('invalid_credentials', $this->stringAt($this->json(), 'error'));
        self::assertTrue($this->reload($this->leaving)->isDeletionPending());
    }

    public function testTheNightlyRunDeletesItOnlyOnceItsDaysHavePassed(): void
    {
        $this->askToGo();
        $id = $this->leaving->getId();

        $this->moveClock('+7 days -5 minutes');
        self::assertSame(0, $this->finalize());
        self::assertNotNull($this->em()->find(User::class, $id));

        $this->moveClock('+7 days +5 minutes');
        self::assertSame(1, $this->finalize());
        $this->em()->clear();
        self::assertNull($this->em()->find(User::class, $id));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM membership WHERE user_id = ?', [$id->toRfc4122()]));
        self::assertSame(1, $this->journalCount('account.deleted'));
    }

    public function testItsAddressLeavesTheJournalAndNothingElseOfIt(): void
    {
        $this->askToGo();
        $before = $this->journalRows();
        self::assertNotContains(self::LEAVING, array_column($before, 'email'), 'the journal names the account by its id, never by its address');
        // An entry written before the journal held names only, as the oldest installations keep them.
        $legacy = $this->em()->getConnection()->fetchOne(
            "INSERT INTO audit_log (id, company_id, entity_type, entity_id, action, actor_user_id, changes, at, ip) VALUES (gen_random_uuid(), NULL, 'user', NULL, 'auth.login_failed', NULL, ?, ?, NULL) RETURNING id",
            [json_encode(['email' => self::LEAVING, 'reason' => 'BadCredentialsException'], \JSON_THROW_ON_ERROR), self::apiNow('-1 day')],
        );

        $this->moveClock('+8 days');
        $this->finalize();

        $after = $this->journalRows();
        self::assertSame(array_column($before, 'action'), \array_slice(array_column($after, 'action'), 0, \count($before)), 'every entry kept, in its place');
        self::assertSame(
            ['email' => 'erased', 'reason' => 'BadCredentialsException'],
            json_decode(Rows::text($this->em()->getConnection()->fetchOne('SELECT changes FROM audit_log WHERE id = ?', [$legacy])), true, 512, \JSON_THROW_ON_ERROR),
            'an older entry naming the address loses it and keeps the rest',
        );
    }

    public function testTheDaysAreThePlatformsToSet(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'account.deletion_days', SettingLevel::Platform, 3, null);
        $this->askToGo();

        $this->moveClock('+3 days +5 minutes');

        self::assertSame(1, $this->finalize());
    }

    /** The date the mail promised is the one kept: days changed since move no deletion already asked, sooner or later. */
    #[DataProvider('daysSetSince')]
    public function testDaysChangedSinceMoveNoDeletionAlreadyAsked(int $days): void
    {
        $this->askToGo();
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'account.deletion_days', SettingLevel::Platform, $days, null);

        $this->moveClock('+7 days -5 minutes');
        self::assertSame(0, $this->finalize(), 'its owner was told they had until then');

        $this->moveClock('+7 days +5 minutes');
        self::assertSame(1, $this->finalize(), 'and that it would be gone after');
    }

    /** @return iterable<string, array{int}> */
    public static function daysSetSince(): iterable
    {
        yield 'fewer' => [3];
        yield 'more' => [30];
    }

    /** One asked before the date was kept with it has no date of its own: it reads the days the platform sets, as it did. */
    public function testADeletionAskedBeforeItsDateWasKeptReadsThePlatformsDays(): void
    {
        $this->askToGo();
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET deletion_final_at = NULL WHERE id = ?', [$this->leaving->getId()->toRfc4122()]);

        $this->moveClock('+7 days -5 minutes');
        self::assertSame(0, $this->finalize());

        $this->moveClock('+7 days +5 minutes');
        self::assertSame(1, $this->finalize());
    }

    /**
     * The release before, started again on this schema by an update taken back, writes the request alone: the moment promised
     * for one it took back is not the next one's.
     */
    public function testARequestTheReleaseBeforeWroteDoesNotKeepTheMomentOfTheOneItTookBack(): void
    {
        $this->askToGo();
        foreach ([null, self::apiNow('+5 days')] as $asked) {
            $this->em()->getConnection()->executeStatement('UPDATE "user" SET deletion_requested_at = ? WHERE id = ?', [$asked, $this->leaving->getId()->toRfc4122()]);
        }

        $this->moveClock('+8 days');
        self::assertSame(0, $this->finalize(), 'asked again five days later, it has its own days');

        $this->moveClock('+12 days +5 minutes');
        self::assertSame(1, $this->finalize());
    }

    public function testAnAccountThatHasBecomeACompanysOnlyOwnerMeanwhileIsKept(): void
    {
        $this->askToGo();
        $this->becomeTheOnlyOwner();

        $this->moveClock('+8 days');

        self::assertSame(0, $this->finalize());
        $this->em()->clear();
        self::assertTrue($this->reload($this->leaving)->isDeletionPending());
    }

    /**
     * The platform may have the nightly run give up rather than wait (`account.deletion_withdrawn_when_sole_owner`): the
     * request is taken back, the journal says so, and the person is told which company keeps them, so they name another
     * owner before asking again. The last owner stays either way.
     */
    public function testWhereThePlatformSaysSoTheRequestOfANewOnlyOwnerIsWithdrawnAndTheyAreTold(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'account.deletion_withdrawn_when_sole_owner', SettingLevel::Platform, true, null);
        $this->askToGo();
        $this->becomeTheOnlyOwner();

        $this->moveClock('+8 days');

        self::assertSame(0, $this->finalize());
        $this->em()->clear();
        self::assertFalse($this->reload($this->leaving)->isDeletionPending());
        self::assertSame(1, $this->journalCount('account.deletion_withdrawn'));
        $this->deliverQueued();
        $mails = array_values(array_filter(self::getMailerMessages(), static fn ($mail): bool => $mail instanceof MimeEmail));
        $message = end($mails);
        self::assertInstanceOf(MimeEmail::class, $message);
        self::assertSame(self::LEAVING, $message->getTo()[0]->getAddress());
        self::assertStringContainsString('Acme', (string) $message->getHtmlBody());
        self::assertStringContainsString('seul propriétaire', (string) $message->getHtmlBody());

        // Withdrawn, it is never tried again.
        $this->moveClock('+9 days');
        self::assertSame(0, $this->finalize());
        self::assertSame(1, $this->journalCount('account.deletion_withdrawn'));
    }

    /**
     * The person is told by the worker, as every mail of a change is: a mail server out of reach that night neither
     * keeps the accounts after theirs waiting nor loses their mail, which goes once it answers.
     */
    public function testAMailServerOutOfReachStopsNeitherTheNightsRunNorTheirMail(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'account.deletion_withdrawn_when_sole_owner', SettingLevel::Platform, true, null);
        $after = $this->createUser('after@twes.local', self::PASSWORD);
        $this->askToGo();
        $this->becomeTheOnlyOwner();
        // Asked an hour later, so the night's run comes to it after the one it withdraws.
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET deletion_requested_at = ? WHERE id = ?', [self::apiNow('+1 hour'), $after->getId()->toRfc4122()]);
        $server = $this->mailServerDown();
        $this->moveClock('+8 days');
        $this->em()->clear();

        static::getContainer()->get(FinalizeAccountDeletionsEveryNight::class)();

        self::assertSame(0, $server->refused, 'the run sends no mail itself');
        self::assertFalse($this->reload($this->leaving)->isDeletionPending());
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = ?', [$after->getId()->toRfc4122()]), 'the account after theirs is deleted the same night');
        $server->down = false;
        $mark = self::mailMark();

        $this->deliverQueued();

        $told = array_values(array_filter(self::mailsSince($mark), static fn ($mail): bool => $mail instanceof MimeEmail && self::LEAVING === $mail->getTo()[0]->getAddress()));
        self::assertCount(1, $told, 'told once');
        self::assertStringContainsString('Acme', (string) $told[0]->getHtmlBody());
    }

    private function becomeTheOnlyOwner(): void
    {
        $owner = $this->em()->getConnection()->fetchOne("SELECT id FROM \"user\" WHERE email = 'owner@twes.local'");
        self::assertIsString($owner);
        $this->em()->getConnection()->executeStatement('UPDATE membership SET role_id = (SELECT role_id FROM membership WHERE user_id = ?) WHERE user_id = ?', [$owner, $this->leaving->getId()->toRfc4122()]);
        $this->em()->getConnection()->executeStatement('DELETE FROM membership WHERE user_id = ?', [$owner]);
    }

    private function askToGo(): void
    {
        $this->login(self::LEAVING, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', '/api/auth/account');
        self::assertResponseIsSuccessful();
    }

    private function finalize(): int
    {
        // The worker starts each run on an empty unit of work; this kernel still holds what the requests loaded.
        $this->em()->clear();

        return static::getContainer()->get(FinalizeAccountDeletions::class)->handle()['deleted'];
    }

    private function journalCount(string $action): int
    {
        $count = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND entity_id = ?', [$action, $this->leaving->getId()->toRfc4122()]);
        self::assertIsInt($count);

        return $count;
    }

    /** @return list<array{action: string, email: ?string}> the journal's entries about the leaving account, oldest first */
    private function journalRows(): array
    {
        $rows = [];
        foreach ($this->em()->getConnection()->fetchAllAssociative("SELECT action, changes->>'email' AS email FROM audit_log WHERE entity_id = ? OR changes->>'email' = ? ORDER BY at, id", [$this->leaving->getId()->toRfc4122(), self::LEAVING]) as $row) {
            self::assertIsString($row['action']);
            self::assertTrue(null === $row['email'] || \is_string($row['email']));
            $rows[] = ['action' => $row['action'], 'email' => $row['email']];
        }

        return $rows;
    }
}
