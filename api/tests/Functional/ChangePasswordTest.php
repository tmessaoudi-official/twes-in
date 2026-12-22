<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email as MimeEmail;

/** A signed-in person changes their own password: checked against the current one, and every session ends after it. */
final class ChangePasswordTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';
    private const string NEXT = 'another-long-enough-password';
    private const string PATH = '/api/auth/password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBuiltInRoles();
    }

    public function testTheNewPasswordSignsInAndTheOldOneNoLongerDoes(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => self::NEXT]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(['password_changed'], $this->securityNotices(), 'its owner is told by mail');
        // The worker sends it, in the account's language, to its address.
        $this->deliverQueued();
        $mail = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertSame('someone@twes.local', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('Mot de passe changé', (string) $mail->getSubject());

        $this->client->request('GET', '/api/auth/me');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, 'the session that changed it is over too');

        $this->login('someone@twes.local', self::PASSWORD);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->login('someone@twes.local', self::NEXT);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(1, $this->audited('auth.password_changed'));
    }

    public function testAWrongCurrentPasswordIsRefusedAndAudited(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::PATH, ['currentPassword' => 'not-the-password', 'newPassword' => self::NEXT]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['current_password', []], $this->refusalOf('currentPassword'));
        self::assertSame(1, $this->audited('auth.password_change_refused'));
        $this->client->request('GET', '/api/auth/me');
        self::assertResponseIsSuccessful();
    }

    public function testAShortOrUnchangedPasswordIsRefusedWithItsReason(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => 'short']);
        self::assertSame(['too_short', []], $this->refusalOf('newPassword'));

        // Fewer characters than the most, in more bytes than the hasher takes: « é » is two.
        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => str_repeat('é', 2049)]);
        self::assertSame(['too_long', []], $this->refusalOf('newPassword'));

        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => self::PASSWORD]);
        self::assertSame(['unchanged', []], $this->refusalOf('newPassword'));

        $this->sendJson('PUT', self::PATH, []);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testGuessingTheCurrentPasswordSharesTheBudgetOfFiveAttempts(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);

        for ($i = 0; $i < 5; ++$i) {
            $this->sendJson('PUT', self::PATH, ['currentPassword' => 'guess-'.$i, 'newPassword' => self::NEXT]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => self::NEXT]);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS, 'the right one does not get round the limit');
        $this->assertTheWaitIsSaid(300);
    }

    /** As at the sign-in, a wrong current password counts toward the lockout of the address it came from. */
    public function testWrongCurrentPasswordsLockThePasswordFromThatAddressAsWrongSignInsDo(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);

        for ($i = 0; $i < 5; ++$i) {
            $this->sendJson('PUT', self::PATH, ['currentPassword' => 'guess-'.$i, 'newPassword' => self::NEXT]);
        }

        $this->em()->clear();
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('someone@twes.local')]);
        self::assertInstanceOf(User::class, $user);
        $until = $this->em()->getConnection()->fetchOne('SELECT locked_until FROM password_address_lock WHERE user_id = :user AND address = :address', ['user' => $user->getId()->toRfc4122(), 'address' => '127.0.0.1']);
        self::assertIsString($until, 'the password is locked from the address the guesses came from');
        self::assertFalse($user->isLockedAt(self::heldNow()), 'and from that address alone');
    }

    public function testSomeoneNotSignedInCannotChangeAPassword(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::PATH, ['currentPassword' => self::PASSWORD, 'newPassword' => self::NEXT]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function audited(string $action): int
    {
        $count = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$action]);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
