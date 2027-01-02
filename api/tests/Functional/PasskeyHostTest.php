<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\Login\PasskeySignInRefused;
use App\Identity\Application\Login\PasskeySignInSettings;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakeAuthenticator;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation answers at its own address and, where it has one, at its Tailscale name (APP_WEBAUTHN_ORIGINS). A
 * passkey works only on the name it was made on, so each address makes and asks for its own: a key made for the other one
 * is said with the address it works at and still counts as a way in, and only one made for a name the installation left
 * is lost.
 */
final class PasskeyHostTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';
    private const string OWN = 'http://localhost:8090';
    private const string TAILNET_NAME = 'shop-pc.tail1234.ts.net';
    /** A port of its own, as development's has (DEV_TAILNET_HOST). */
    private const string TAILNET = 'https://'.self::TAILNET_NAME.':8444';

    private mixed $envBefore = null;
    private mixed $serverBefore = null;

    protected function setUp(): void
    {
        $this->envBefore = $_ENV['APP_WEBAUTHN_ORIGINS'] ?? null;
        $this->serverBefore = $_SERVER['APP_WEBAUTHN_ORIGINS'] ?? null;
        $_ENV['APP_WEBAUTHN_ORIGINS'] = $_SERVER['APP_WEBAUTHN_ORIGINS'] = self::OWN.','.self::TAILNET;
        parent::setUp();
        $this->seedBuiltInRoles();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_ENV['APP_WEBAUTHN_ORIGINS'], $_SERVER['APP_WEBAUTHN_ORIGINS']);
        if (null !== $this->envBefore) {
            $_ENV['APP_WEBAUTHN_ORIGINS'] = $this->envBefore;
        }
        if (null !== $this->serverBefore) {
            $_SERVER['APP_WEBAUTHN_ORIGINS'] = $this->serverBefore;
        }
    }

    public function testEveryAddressIsSaidWhicheverIsAsked(): void
    {
        $places = [['host' => 'localhost', 'address' => self::OWN], ['host' => self::TAILNET_NAME, 'address' => self::TAILNET]];

        $this->at(self::OWN);
        self::assertSame(['places' => $places], $this->json()['passkeys'] ?? null);
        $this->at(self::TAILNET);
        self::assertSame(['places' => $places], $this->json()['passkeys'] ?? null, 'a public answer, the same for everyone');
    }

    public function testEachAddressMakesAndTakesItsOwnPasskey(): void
    {
        $own = new FakeAuthenticator(self::OWN);
        $this->at(self::OWN);
        $this->withPasskey('someone@twes.local', $own, authenticatorApp: true);
        $this->signOut();

        $this->at(self::TAILNET);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $options = $this->json();
        self::assertSame(self::TAILNET_NAME, $this->stringAt($this->section($options, 'rp'), 'id'));
        $tailnet = new FakeAuthenticator(self::TAILNET, self::TAILNET_NAME);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => $tailnet->register($options)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        foreach ([[self::TAILNET, $tailnet], [self::OWN, $own], [self::TAILNET, $tailnet]] as [$address, $authenticator]) {
            $this->signOut();
            $this->at($address);
            $this->postJson('/api/auth/login', ['email' => 'someone@twes.local', 'password' => self::PASSWORD]);
            $asked = $this->requestOptions();
            // Only the key made for this address is asked for: the other could not answer here.
            self::assertSame([$authenticator->id()], \array_map(static fn (mixed $c): mixed => \is_array($c) ? $c['id'] ?? null : null, $this->arrayAt($asked, 'allowCredentials')));
            $this->postJson('/api/auth/mfa/passkey-login', ['credential' => $authenticator->assert($asked)]);
            self::assertResponseIsSuccessful($address);
        }
    }

    public function testAPasskeyOfTheOtherAddressIsSaidWithWhereItWorksAndIsNotLost(): void
    {
        $this->withPasskeyOfTheOtherAddress('someone@twes.local');

        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([[true, self::OWN]], $this->whereTheyWork());
        $this->getJson('/api/auth/me');
        $mfa = $this->section($this->json(), 'mfa');
        self::assertSame([1, 0, 0], [$mfa['passkeys'] ?? null, $mfa['passkeysHere'] ?? null, $mfa['passkeysGone'] ?? null]);
        self::assertFalse($this->section($this->json(), 'stepUpProof')['passkey'] ?? null, 'a key that cannot answer here is not offered as a proof');

        foreach (['/api/auth/step-up/passkey/options', '/api/auth/mfa/recovery-codes/passkey/options'] as $path) {
            $this->postJson($path, null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $path);
            self::assertSame(['error' => 'passkey_other_address'], $this->json(), $path);
        }
    }

    /**
     * An account whose only second factor is a key of the other address is told so at sign-in, and gets in here with a
     * recovery code, which lets it add a key for this address at once.
     */
    public function testAnAccountWithOnlyAPasskeyOfTheOtherAddressComesInWithARecoveryCode(): void
    {
        $this->at(self::OWN);
        $codes = $this->withPasskey('someone@twes.local', new FakeAuthenticator(self::OWN), authenticatorApp: false);
        $this->signOut();

        $this->at(self::TAILNET);
        $this->postJson('/api/auth/login', ['email' => 'someone@twes.local', 'password' => self::PASSWORD]);
        $this->postJson('/api/auth/mfa/passkey-login/options', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(['error' => 'passkey_other_address'], $this->json());

        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0] ?? '']);
        self::assertResponseIsSuccessful();
        $this->postJson('/api/auth/step-up', ['password' => self::PASSWORD, 'code' => $codes[1] ?? '']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        self::assertResponseIsSuccessful();
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator(self::TAILNET, self::TAILNET_NAME))->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([[true, self::OWN], [false, self::TAILNET]], $this->whereTheyWork());
    }

    /**
     * Where a second factor is required of that account, a step-up here cannot ask for a key that only answers there: it
     * asks a recovery code beside the password, or the key this address needs could never be added. The password alone
     * stays refused.
     */
    public function testARequiredKeyOfTheOtherAddressIsReplacedByARecoveryCodeBesideThePassword(): void
    {
        $this->at(self::OWN);
        $codes = $this->withPasskey('someone@twes.local', new FakeAuthenticator(self::OWN), authenticatorApp: false, company: $this->createCompany('Acme'));
        $this->em()->getConnection()->executeStatement('UPDATE company SET mfa_required = true');
        $this->getJson('/api/auth/me');
        self::assertSame(['passkey' => true, 'code' => false, 'password' => false], $this->json()['stepUpProof'] ?? null, 'where the key works, it is the proof');
        $this->signOut();

        $this->at(self::TAILNET);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]]);
        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        self::assertSame(['passkey' => false, 'code' => true, 'password' => true], $this->json()['stepUpProof'] ?? null);
        $this->postJson('/api/auth/step-up', ['password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['error' => 'invalid_code'], $this->json());
        $this->postJson('/api/auth/step-up', ['password' => self::PASSWORD, 'code' => $codes[1]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator(self::TAILNET, self::TAILNET_NAME))->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson('/api/auth/me');
        self::assertSame(['passkey' => true, 'code' => false, 'password' => false], $this->json()['stepUpProof'] ?? null, 'this address has its own key now');
    }

    /** What the browser says it is on wins over the Host a proxy hands over; a name nobody configured is never bound to. */
    public function testTheAddressIsOneOfTheConfiguredOnesWhateverTheRequestSays(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->at(self::OWN);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $boundTo = function (?string $origin): string {
            $this->postJson('/api/auth/mfa/passkeys/options', null, server: null === $origin ? [] : ['HTTP_ORIGIN' => $origin]);
            self::assertResponseIsSuccessful();

            return $this->stringAt($this->section($this->json(), 'rp'), 'id');
        };

        self::assertSame(self::TAILNET_NAME, $boundTo(self::TAILNET));
        self::assertSame('localhost', $boundTo('https://evil.example'));
        self::assertSame('localhost', $boundTo('https://'.self::TAILNET_NAME.':9999'), 'an origin is compared whole, its port included');
        $this->signOut();

        $this->at('https://evil.example');
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        self::assertSame('localhost', $boundTo(null));
    }

    /** A ceremony begun at one address is not finished with an answer from the other. */
    public function testACeremonyIsFinishedWhereItWasBegun(): void
    {
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->at(self::TAILNET);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);

        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator(self::OWN, self::TAILNET_NAME))->register($this->json())]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['error' => 'invalid_passkey'], $this->json());
    }

    public function testAPasskeyMadeBeforeItsNameWasKeptIsReadAsMadeOnTheInstallationsOwn(): void
    {
        $authenticator = new FakeAuthenticator(self::OWN);
        $this->at(self::OWN);
        $this->withPasskey('someone@twes.local', $authenticator, authenticatorApp: false);
        $this->em()->getConnection()->executeStatement('UPDATE passkey SET host = NULL');

        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([[false, self::OWN]], $this->whereTheyWork());
        $this->signOut();
        $this->at(self::OWN);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkey-login', ['credential' => $authenticator->assert($this->requestOptions())]);
        self::assertResponseIsSuccessful();
    }

    /** A key of the other address is a way in, so the app beside it may go, and either key may, but not the last. */
    public function testAKeyOfEitherAddressIsAWayIn(): void
    {
        $this->withPasskeyOfTheOtherAddress('someone@twes.local');
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->em()->getConnection()->executeStatement('UPDATE company SET mfa_required = true');
        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$this->passkeyIds()[0]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'mfa_last_factor'], $this->json());
    }

    /**
     * A key made for a name the installation has left still asks for a second factor at sign-in and can answer none: an
     * app removed beside it alone would lock its account out, so it goes once that key is removed, or another added.
     */
    public function testAnAuthenticatorIsNotRemovedWhileThePasskeysLeftWorkNowhere(): void
    {
        $this->withPasskeyLeftBehind('someone@twes.local');
        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([[true, null]], $this->whereTheyWork());
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'mfa_passkeys_elsewhere'], $this->json());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM "user" WHERE email = ? AND totp_confirmed_at IS NOT NULL', ['someone@twes.local']), 'the app stays');
        $this->getJson('/api/auth/me');
        self::assertSame(1, $this->section($this->json(), 'mfa')['passkeysGone'] ?? null);

        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$this->passkeyIds()[0]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'with no key left, the password alone opens the account again');
    }

    /** The one key that still answers is the last factor, whatever keys of a name left behind are listed beside it. */
    public function testTheLastPasskeyThatStillWorksIsNotRemovedBesideOnesThatDoNot(): void
    {
        $this->withPasskeyLeftBehind('someone@twes.local');
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator(self::OWN))->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'a key that works stands beside the app');
        [$old, $new] = $this->passkeyIds();

        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$new);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'mfa_passkeys_elsewhere'], $this->json());

        $company = $this->em()->getConnection();
        $company->executeStatement('UPDATE company SET mfa_required = true');
        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$new);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'mfa_last_factor'], $this->json(), 'said as such where a second factor is required');
        self::assertSame([$old, $new], $this->passkeyIds());

        $company->executeStatement('UPDATE company SET mfa_required = false');
        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$old);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'the one that no longer works goes');
        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$new);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'then the last one, where none is required');
    }

    public function testAPasskeyThatWorksNowhereDoesNotSignInAlone(): void
    {
        $this->em()->persist(new Setting(SettingAddress::platform(), PasskeySignInSettings::ALLOWED, true, self::heldNow()));
        $this->em()->flush();
        $this->withPasskeyLeftBehind('someone@twes.local');

        $this->sendJson('PUT', '/api/auth/mfa/passkey-sign-in', ['enabled' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(PasskeySignInRefused::NEEDS_PASSKEY, $this->json()['error'] ?? null);
    }

    /** The page open at this address: every later request goes there, as a browser's do. */
    private function at(string $address): void
    {
        $this->client->request('GET', $address.'/api/health', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    /** Signed in at the Tailscale address, just proved, with an app and a passkey made at the installation's own. */
    private function withPasskeyOfTheOtherAddress(string $email): void
    {
        $this->at(self::OWN);
        $this->withPasskey($email, new FakeAuthenticator(self::OWN), authenticatorApp: true, company: $this->createCompany('Acme'));
        $this->signOut();
        $this->at(self::TAILNET);
        $this->login($email, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
    }

    /** Signed in, just proved, with an app and a passkey made for a name the installation has left since. */
    private function withPasskeyLeftBehind(string $email): void
    {
        $this->at(self::OWN);
        $this->withPasskey($email, new FakeAuthenticator(self::OWN), authenticatorApp: true, company: $this->createCompany('Acme'));
        $this->em()->getConnection()->executeStatement("UPDATE passkey SET host = 'old-name.tail1234.ts.net'");
    }

    /** @return list<string> the signed-in account's passkeys, oldest first */
    private function passkeyIds(): array
    {
        $this->getJson('/api/auth/mfa/passkeys');

        return \array_map(static fn (mixed $p): string => \is_array($p) && \is_string($p['id'] ?? null) ? $p['id'] : '', array_values($this->arrayAt($this->json(), 'passkeys')));
    }

    private function signOut(): void
    {
        $this->client->getCookieJar()->clear();
    }

    /** @return list<mixed> the recovery codes given with a first factor */
    private function withPasskey(string $email, FakeAuthenticator $authenticator, bool $authenticatorApp, ?Company $company = null): array
    {
        // A clerk: an owner reached over Tailscale carries a second factor whatever the company says.
        $this->createUser($email, self::PASSWORD, $company, ['customer.read'], 'Clerk', authenticator: $authenticatorApp ?: null);
        $this->login($email, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Laptop', 'credential' => $authenticator->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return array_values($this->arrayAt($this->json(), 'recoveryCodes'));
    }

    /** @return array<string, mixed> */
    private function requestOptions(): array
    {
        $this->postJson('/api/auth/mfa/passkey-login/options', null);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return list<array{mixed, mixed}> of each listed passkey, in the list's order, whether it works elsewhere than here and where it works */
    private function whereTheyWork(): array
    {
        return \array_map(static fn (mixed $p): array => \is_array($p) ? [$p['elsewhere'] ?? null, $p['address'] ?? null] : [null, null], array_values($this->arrayAt($this->json(), 'passkeys')));
    }
}
