<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * A write that ends its own session leaves nobody to ask what became of it: sent again after its answer was lost, it
 * meets a session that is over. The refusal then says what ended the session, so the sign-in page can say what was done.
 */
final class SessionEndAnswerTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    public function testAPasswordChangeSentAgainIsToldThePasswordWasChanged(): void
    {
        $change = ['currentPassword' => self::PASSWORD, 'newPassword' => 'another-long-password'];
        $held = $this->signedIn();
        $this->sendJson('PUT', '/api/auth/password', $change);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        // The answer was lost: the browser still carries the session it asked with, on whatever it asks next.
        foreach ([['PUT', '/api/auth/password', $change], ['GET', '/api/auth/me', null]] as [$method, $path, $body]) {
            $this->client->getCookieJar()->set($held);
            $this->sendJson($method, $path, $body);

            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, $path);
            self::assertSame(['error' => 'authentication_required', 'done' => 'password_changed'], $this->json(), $path);
        }
    }

    public function testAnAccountsDeletionSentAgainIsToldTheAccountIsClosedAndUntilWhen(): void
    {
        $held = $this->signedIn();
        $this->stepUp(self::PASSWORD);
        self::assertResponseIsSuccessful();
        $this->sendJson('DELETE', '/api/auth/account');
        self::assertResponseIsSuccessful();
        $finalAt = $this->stringAt($this->json(), 'finalAt');

        $this->client->getCookieJar()->set($held);
        $this->sendJson('DELETE', '/api/auth/account');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(['error' => 'authentication_required', 'done' => 'account_deletion', 'finalAt' => $finalAt], $this->json());

        // Signed in again, the person took it back: the session it ended says nothing of it any more.
        $this->login('someone@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        $this->client->getCookieJar()->set($held);
        $this->sendJson('DELETE', '/api/auth/account');
        self::assertSame(['error' => 'authentication_required'], $this->json());
    }

    public function testASessionEndedAnyOtherWayAndNoSessionAtAllAreToldNothing(): void
    {
        $held = $this->signedIn();
        $this->postJson('/api/auth/logout', null);
        $this->client->getCookieJar()->set($held);
        $this->getJson('/api/auth/me');
        self::assertSame(['error' => 'authentication_required'], $this->json(), 'signed out');

        // Another session changes the password: the one signed out before it was not ended by that.
        $this->client->getCookieJar()->clear();
        $this->signedIn();
        $this->sendJson('PUT', '/api/auth/password', ['currentPassword' => self::PASSWORD, 'newPassword' => 'another-long-password']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(1, $this->em()->getConnection()->executeStatement("UPDATE user_session SET revoked_at = revoked_at - INTERVAL '1 minute' WHERE session_hash = ?", [hash('sha256', $held->getValue())]));
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($held);
        $this->getJson('/api/auth/me');
        self::assertSame(['error' => 'authentication_required'], $this->json(), 'ended before the change');

        $this->client->getCookieJar()->clear();
        $this->getJson('/api/auth/me');
        self::assertSame(['error' => 'authentication_required'], $this->json(), 'nobody');
    }

    /** The session's cookie, once a request of its own has been recorded. */
    private function signedIn(): Cookie
    {
        if (null === $this->em()->getRepository(User::class)->findOneBy(['email' => 'someone@twes.local'])) {
            $this->createUser('someone@twes.local', self::PASSWORD);
            // Chosen well before: a password as new as the session would be read as what ended it.
            $this->em()->getConnection()->executeStatement("UPDATE \"user\" SET password_changed_at = password_changed_at - INTERVAL '1 day'");
        }
        $this->login('someone@twes.local', self::PASSWORD);
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
        foreach ($this->client->getCookieJar()->all() as $cookie) {
            if (1 === $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_session WHERE session_hash = ?', [hash('sha256', $cookie->getValue())])) {
                return $cookie;
            }
        }
        self::fail('No session cookie.');
    }
}
