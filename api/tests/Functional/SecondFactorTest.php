<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\RecoveryCodeEntry;
use App\Identity\Domain\ValueObject\RecoveryCode;
use App\Identity\Infrastructure\Mfa\OtphpTotpCodes;
use App\Identity\Infrastructure\Mfa\SodiumSecretCipher;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second factor, end to end.
 *
 * The rule this whole design exists to satisfy is the first test below: a password-only session is refused
 * everywhere, and it is refused because no session was ever created — not because a check was remembered at
 * each endpoint. Nothing in `access_control` or in any voter knows about MFA (ruling of 2026-09-10).
 */
final class SecondFactorTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';

    /** The same key api/.env.test gives the application, so a fixture encrypts what production can read. */
    private const string TEST_KEY = 'Fh0hAlB8Q7xUq0mJ0zRz2s4vXn6yKbPd8eGtWc3AjQY=';

    /** A key the application does not hold: a secret sealed with it is what every secret looks like after APP_MFA_KEY rotates. */
    private const string ROTATED_AWAY_KEY = 'AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBuiltInRoles();
    }

    public function testAPasswordAloneBuysNothingWhenASecondFactorIsEnrolled(): void
    {
        $this->enrolledUser('someone@twes.local');

        $this->login('someone@twes.local', self::PASSWORD);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));

        // The point of the whole exercise: no session was created, so everything behind the firewall refuses.
        $this->getJson('/api/auth/me');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->getJson('/api/me/companies');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheCodeCompletesTheLogin(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);

        self::assertResponseIsSuccessful();
        // Completing the second factor answers exactly what a one-step login answers: the same handler runs.
        self::assertSame('someone@twes.local', $this->stringAt($this->section($this->json(), 'user'), 'email'));

        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
    }

    public function testAWrongCodeDoesNotCompleteIt(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        $this->postJson('/api/auth/mfa/verify', ['code' => '000000']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->getJson('/api/auth/me');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * The password step of a two-step sign-in stops before the event Symfony strengthens a stored hash on: without its own
     * turn there, the accounts asking the most care would keep the weakest hashes for ever.
     */
    public function testAPasswordStoredWithOlderParametersIsStrengthenedThoughASecondFactorIsStillOwed(): void
    {
        $this->enrolledUser('someone@twes.local');
        $weaker = password_hash(self::PASSWORD, \PASSWORD_BCRYPT, ['cost' => 4]);
        $stamp = $this->storePassword($weaker);

        $this->login('someone@twes.local', 'not-the-password');
        self::assertSame($weaker, $this->stored('password_hash'), 'a wrong password changes nothing');

        $this->login('someone@twes.local', self::PASSWORD);
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));
        $strengthened = $this->stored('password_hash');
        self::assertStringStartsWith('$argon2id$', $strengthened);
        self::assertTrue(password_verify(self::PASSWORD, $strengthened));
        self::assertSame($stamp, $this->stored('security_stamp'), 'the same password: no session ends for it');

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
        self::assertResponseIsSuccessful();
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));
        self::assertSame($strengthened, $this->stored('password_hash'), 'one already as strong is left as it is');
    }

    public function testACodeIsNotAcceptedTwice(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);
        $code = $this->currentCode();

        $this->postJson('/api/auth/mfa/verify', ['code' => $code]);
        self::assertResponseIsSuccessful();

        // Same code, same window, second session: still valid arithmetically, and still refused.
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/verify', ['code' => $code]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** Two sessions racing one code take turns on the account's row, so the second finds the code already spent. */
    public function testACodeIsSpentWhileTheAccountsRowIsLocked(): void
    {
        $codes = $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);
        $this->client->enableProfiler();
        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
        self::assertResponseIsSuccessful();
        self::assertLockedBefore($this->sqlOfTheLastRequest(), '"user"', 'UPDATE "user"');

        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        $this->client->enableProfiler();
        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);
        self::assertResponseIsSuccessful();
        self::assertLockedBefore($this->sqlOfTheLastRequest(), '"user"', 'DELETE FROM recovery_code');
    }

    /** The spend is a transaction, and a refusal leaves it committed: the wrong code is still on the record. */
    public function testAWrongCodeIsAuditedThoughItSpentNothing(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        $this->postJson('/api/auth/mfa/verify', ['code' => '000000']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(
            ['{"reason": "bad_code"}'],
            $this->em()->getConnection()->fetchFirstColumn("SELECT changes::text FROM audit_log WHERE action = 'auth.mfa_failed'"),
        );
    }

    /** The half-login the password opened is not the session the code completes: a planted id would ride it otherwise. */
    public function testTheSessionIdChangesWhenTheCodeCompletesTheLogin(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);
        $before = $this->client->getCookieJar()->get(self::SESSION_COOKIE)?->getValue();

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
        self::assertResponseIsSuccessful();
        $after = $this->client->getCookieJar()->get(self::SESSION_COOKIE)?->getValue();

        self::assertNotNull($before, 'the password step keeps the half-login in a session');
        self::assertNotNull($after);
        self::assertNotSame($before, $after);
    }

    public function testVerifyingWithoutHavingPassedThePasswordIsRefused(): void
    {
        $this->enrolledUser('someone@twes.local');

        // No login first: there is no pending second factor to complete, so the code is worth nothing.
        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAUserWithNoSecondFactorLogsInAsBefore(): void
    {
        $this->createUser('plain@twes.local', self::PASSWORD);

        $this->login('plain@twes.local', self::PASSWORD);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('mfaRequired', $this->json());
        self::assertSame('plain@twes.local', $this->stringAt($this->section($this->json(), 'user'), 'email'));
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
    }

    public function testARecoveryCodeAlsoCompletesTheLoginAndIsThenSpent(): void
    {
        $codes = $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);
        self::assertResponseIsSuccessful();
        // The screen counts what is left, so it can ask for new codes before the last one goes.
        $this->client->request('GET', '/api/auth/me');
        self::assertSame(9, $this->section($this->json(), 'mfa')['recoveryCodes'] ?? null);

        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * The limiter behind the second factor (five in five minutes) counts guesses: an attempt is spent before it is
     * checked, and a right code gives back what it spent, so a person signing in again and again is never held back.
     * Recovery codes are right and spent once each, so they are how a run of right codes is made.
     */
    public function testRightCodesNeverMeetTheLimiterAtTheLoginStep(): void
    {
        $codes = $this->enrolledUser('someone@twes.local');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->signOut();
            $this->login('someone@twes.local', self::PASSWORD);
            $this->postJson('/api/auth/mfa/verify', ['code' => $codes[$attempt]]);
            self::assertResponseIsSuccessful();
        }
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[5]]);

        self::assertResponseIsSuccessful();
    }

    public function testRightCodesNeverMeetTheLimiterWhenReplacingTheRecoveryCodes(): void
    {
        $codes = $this->enrolledUser('someone@twes.local');
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->signOut();
            $this->login('someone@twes.local', self::PASSWORD);
            $this->postJson('/api/auth/mfa/verify', ['code' => $codes[$attempt]]);
            self::assertResponseIsSuccessful();
        }

        // Signed in after five right codes, the budget both sites share is whole: a right authenticator code is taken.
        $this->postJson('/api/auth/mfa/recovery-codes', ['code' => $this->currentCode()]);

        self::assertResponseIsSuccessful();
    }

    public function testAnotherAccountSigningInClosesTheSecondFactorTheFirstOwed(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->createUser('other@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));

        // Same browser, a different account signs in: the first account's half-login must not survive it.
        $this->login('other@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame('mfa_not_pending', $this->stringAt($this->json(), 'error'));
    }

    public function testAFailedPasswordAttemptClosesTheSecondFactorAnEarlierOneOwed(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));

        $this->login('someone@twes.local', 'not-the-password');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame('mfa_not_pending', $this->stringAt($this->json(), 'error'));
    }

    /**
     * The limiter paces guesses, it never stops them: five a window, for as long as the attacker cares to wait.
     * Wrong codes must lock the password from their address, the way wrong passwords do.
     */
    public function testWrongCodesLockThePasswordFromTheirAddressAsWrongPasswordsDo(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        for ($i = 0; $i < 5; ++$i) {
            $this->postJson('/api/auth/mfa/verify', ['code' => '000000']);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
            self::assertSame('invalid_code', $this->stringAt($this->json(), 'error'));
        }
        self::assertSame(['second_factor_address_locked'], $this->securityNotices(), 'the code that sets the lock tells its owner by mail, as a lock set after the right password');

        // The right code now buys nothing, and what refuses it is the lock: a limiter would say too_many_attempts.
        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame('account_locked', $this->stringAt($this->json(), 'error'));

        // And the lock is the address's, not this session's: the password step refuses a fresh browser there too, as it
        // refuses a wrong password, so the lock never says whether the password was right.
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame('invalid_credentials', $this->stringAt($this->json(), 'error'));
    }

    /**
     * A secret the current key cannot read is not a wrong guess: nobody could have typed a code it accepts. Rotating
     * APP_MFA_KEY must not lock every enrolled account five attempts in, out of the password step as well (docs/SPEC.md
     * § 8 row 26). The login is still refused, and the refusal still answers invalid_code.
     */
    public function testASecretTheCurrentKeyCannotReadDoesNotCountTowardTheLock(): void
    {
        $this->enrolledUser('someone@twes.local', self::ROTATED_AWAY_KEY);
        $this->login('someone@twes.local', self::PASSWORD);

        // Five: the lock's budget. A sixth would meet the verify limiter, whose budget is also five, and prove nothing.
        for ($i = 0; $i < 5; ++$i) {
            $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
            self::assertSame('invalid_code', $this->stringAt($this->json(), 'error'));
        }

        $this->getJson('/api/auth/me');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $count = $this->em()->getConnection()->fetchOne('SELECT failed_login_count FROM "user" WHERE email = ?', ['someone@twes.local']);
        self::assertSame(0, is_numeric($count) ? (int) $count : -1, 'an unreadable secret is not a wrong credential');

        // Not locked: the password step still answers with the second factor it owes, not account_locked.
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->boolAt($this->json(), 'mfaRequired'));
    }

    /** After a rotation a recovery code is the way back in, so the unreadable secret must not stand in its way. */
    public function testARecoveryCodeStillCompletesTheLoginWhenTheSecretCannotBeRead(): void
    {
        $codes = $this->enrolledUser('someone@twes.local', self::ROTATED_AWAY_KEY);
        $this->login('someone@twes.local', self::PASSWORD);

        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);

        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
    }

    /**
     * Wrong codes lock the password, which a recovery code then still gets past: ten characters of a 31-letter alphabet
     * are out of a guesser's reach, unlike the million six-digit codes the lock is there for, and the owner whose own
     * slips set the lock needs a way in. The lock stays for the six digits and the password.
     */
    public function testARecoveryCodeStillCompletesTheLoginOnALockedPasswordWhileTheCodeStaysRefused(): void
    {
        $codes = $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);
        // The owner's own slips, which spend the codes' budget as they set the lock: the way in has a budget of its own.
        for ($i = 0; $i < 5; ++$i) {
            $this->postJson('/api/auth/mfa/verify', ['code' => '000000']);
            self::assertSame('invalid_code', $this->stringAt($this->json(), 'error'));
        }
        $this->postJson('/api/auth/mfa/verify', ['code' => $this->currentCode()]);
        self::assertSame('account_locked', $this->stringAt($this->json(), 'error'), 'six digits stay refused on the lock');

        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);

        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
        // The codes' budget is given back with the sign-in: the session opened can prove who is at the screen at once.
        $this->postJson('/api/auth/step-up', ['password' => 'not-the-password']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertSame('invalid_credentials', $this->stringAt($this->json(), 'error'), 'the password stays locked after the way in');
    }

    /** The way past the lock is paced as the codes are: a try is spent before the code is checked, and five are all there are. */
    public function testRecoveryCodesHaveABudgetOfFiveOfTheirOwn(): void
    {
        $this->enrolledUser('someone@twes.local');
        $this->login('someone@twes.local', self::PASSWORD);

        for ($i = 0; $i < 5; ++$i) {
            $this->postJson('/api/auth/mfa/verify', ['code' => 'aaaaa-aaaaa']);
            self::assertSame('invalid_code', $this->stringAt($this->json(), 'error'));
        }

        $this->postJson('/api/auth/mfa/verify', ['code' => 'aaaaa-aaaaa']);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(300);
    }

    /**
     * Enrols a user the way the use cases will, and hands back the raw recovery codes.
     *
     * @return list<string>
     */
    private function enrolledUser(string $email, string $key = self::TEST_KEY): array
    {
        $user = $this->createUser($email, self::PASSWORD);
        $codes = new OtphpTotpCodes();

        // Built here rather than pulled from the container: these are ports, so nothing injects them until
        // the use cases do, and the test container prunes what nothing injects. The key is .env.test's.
        $this->secret = $codes->generateSecret();
        $user->beginTotpEnrolment((new SodiumSecretCipher($key))->encrypt($this->secret), self::heldNow());

        // Confirmed one step in the past, so the code these tests use now is newer than the one already spent.
        $earlier = self::heldNow()->modify('-30 seconds');
        $user->confirmTotpEnrolment($codes->verify($this->secret, $codes->codeAt($this->secret, $earlier), $earlier) ?? 0, self::heldNow());

        $raw = [];
        foreach (RecoveryCode::generateSet(10) as $code) {
            $raw[] = $code->raw;
            $this->em()->persist(new RecoveryCodeEntry($user, $code->hash(), self::heldNow()));
        }
        $this->em()->flush();

        return $raw;
    }

    /** @return string the account's security stamp */
    private function storePassword(string $hash): string
    {
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET password_hash = ? WHERE email = ?', [$hash, 'someone@twes.local']);
        $this->em()->clear();

        return $this->stored('security_stamp');
    }

    private function stored(string $column): string
    {
        $value = $this->em()->getConnection()->fetchOne(\sprintf('SELECT %s FROM "user" WHERE email = ?', $column), ['someone@twes.local']);
        self::assertIsString($value);

        return $value;
    }

    private function currentCode(): string
    {
        return self::authenticatorCode($this->secret);
    }

    private function signOut(): void
    {
        $this->client->getCookieJar()->clear();
    }
}
