<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\Login\PasskeySignInRefused;
use App\Identity\Application\Login\PasskeySignInSettings;
use App\Identity\Application\Mfa\Passkey\PasskeyHostSettings;
use App\Identity\Application\Mfa\Passkey\PasskeysFollowTheirName;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\InvalidSettingValue;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakeAuthenticator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the installation's passkeys are bound (docs/SPEC.md § 7, 2026-10-31 21:14, Q1 a): the installation's own name as
 * shipped, the shop's Tailscale name once its operators switch them there. A passkey works only on the name it was made
 * on, so the switch is refused while an account's only second factor is a passkey, and once it moves, whoever holds a
 * key made on the other name is told, and sees which of their keys no longer work.
 */
final class PasskeyHostTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';
    private const string TAILNET = 'shop-pc.tail1234.ts.net';
    private const string SETTING = '/api/platform/settings/'.PasskeyHostSettings::ON_TAILNET_NAME;

    /** @var array<string, array{env: mixed, server: mixed}> */
    private array $before = [];

    protected function setUp(): void
    {
        $names = [
            'TAILNET_HOST' => 'testOnWithNoTailscaleNameIsRefused' === $this->name() ? '' : self::TAILNET,
            'APP_WEBAUTHN_ORIGINS' => 'http://localhost:8090,https://'.self::TAILNET,
        ];
        foreach ($names as $name => $value) {
            $this->before[$name] = ['env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        parent::setUp();
        $this->seedBuiltInRoles();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->before as $name => $before) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $before['env']) {
                $_ENV[$name] = $before['env'];
            }
            if (null !== $before['server']) {
                $_SERVER[$name] = $before['server'];
            }
        }
    }

    public function testAsShippedPasskeysAreBoundToTheInstallationsOwnNameEvenWithATailscaleName(): void
    {
        self::assertSame(['host' => 'localhost', 'address' => 'http://localhost:8090'], $this->healthPasskeys());

        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        self::assertSame('localhost', $this->stringAt($this->section($this->json(), 'rp'), 'id'));
    }

    public function testAPasskeyMadeBeforeItsNameWasKeptIsReadAsMadeOnTheInstallationsOwn(): void
    {
        $authenticator = new FakeAuthenticator();
        $this->withPasskey('someone@twes.local', $authenticator, authenticatorApp: false);
        $this->em()->getConnection()->executeStatement('UPDATE passkey SET host = NULL');

        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([false], $this->elsewhere());
        $this->signOut();
        $this->login('someone@twes.local', self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkey-login', ['credential' => $authenticator->assert($this->requestOptions())]);
        self::assertResponseIsSuccessful();
    }

    public function testRefusedWhileAnAccountsOnlySecondFactorIsAPasskey(): void
    {
        $this->withPasskey('someone@twes.local', new FakeAuthenticator(), authenticatorApp: false);
        $this->signOut();

        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => PasskeyHostSettings::ON_TAILNET_NAME, 'reason' => PasskeysFollowTheirName::PASSKEY_ONLY_FACTOR, 'params' => ['count' => 1]]], $this->refusals());
        self::assertSame(['host' => 'localhost', 'address' => 'http://localhost:8090'], $this->healthPasskeys(), 'nothing moved');
    }

    public function testAPageSaveIsRefusedAsOneKeyIs(): void
    {
        $this->withPasskey('someone@twes.local', new FakeAuthenticator(), authenticatorApp: false);
        $this->signOut();

        $this->asOperator();
        $this->sendJson('PUT', '/api/platform/settings', ['changes' => [['key' => PasskeyHostSettings::ON_TAILNET_NAME, 'value' => true, 'version' => 0]]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(PasskeysFollowTheirName::PASSKEY_ONLY_FACTOR, $this->refusals()[0]['reason'] ?? null);
        self::assertSame(['host' => 'localhost', 'address' => 'http://localhost:8090'], $this->healthPasskeys(), 'nothing moved');
    }

    public function testSayingAgainWhereThePasskeysAlreadyAreMovesNothingAndIsNotRefused(): void
    {
        $this->withPasskey('someone@twes.local', new FakeAuthenticator(), authenticatorApp: false);
        $this->signOut();

        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => false]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->securityNotices());
    }

    public function testOnWithNoTailscaleNameIsRefused(): void
    {
        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(PasskeysFollowTheirName::NO_TAILNET_NAME, $this->refusals()[0]['reason'] ?? null);
    }

    public function testSwitchedThePasskeysMoveToTheTailscaleNameAndTheirHoldersAreTold(): void
    {
        $old = new FakeAuthenticator();
        $this->withPasskey('someone@twes.local', $old, authenticatorApp: true);
        $this->signOut();

        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame(['passkeys_moved'], $this->securityNotices(), 'the one account holding a key made on the old name');
        self::assertSame(['host' => self::TAILNET, 'address' => 'https://'.self::TAILNET], $this->healthPasskeys());
        $this->signOut();

        $this->login('someone@twes.local', self::PASSWORD);
        $this->getJson('/api/auth/me');
        self::assertSame(1, $this->section($this->json(), 'mfa')['passkeysElsewhere'] ?? null);
        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([true], $this->elsewhere());

        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $options = $this->json();
        self::assertSame(self::TAILNET, $this->stringAt($this->section($options, 'rp'), 'id'));
        $new = new FakeAuthenticator('https://'.self::TAILNET, self::TAILNET);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => $new->register($options)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson('/api/auth/mfa/passkeys');
        self::assertSame([true, false], $this->elsewhere());

        // Only the key made on the name in force is asked for: the old one could not answer.
        $this->postJson('/api/auth/step-up/passkey/options', null);
        self::assertResponseIsSuccessful();
        self::assertSame([$new->id()], array_map(static fn (mixed $c): mixed => \is_array($c) ? $c['id'] ?? null : null, $this->arrayAt($this->json(), 'allowCredentials')));
    }

    /**
     * A key made on the name left behind still asks for a second factor at sign-in and can answer none: an app removed
     * beside it alone would lock its account out, so it goes once that key is removed, or another added.
     */
    public function testAnAuthenticatorIsNotRemovedWhileThePasskeysLeftWorkOnlyElsewhere(): void
    {
        $this->withPasskeyLeftBehind('someone@twes.local');
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'mfa_passkeys_elsewhere'], $this->json());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM "user" WHERE email = ? AND totp_confirmed_at IS NOT NULL', ['someone@twes.local']), 'the app stays');
        $this->getJson('/api/auth/me');
        self::assertFalse($this->section($this->json(), 'stepUpProof')['passkey'] ?? null, 'a key that cannot answer is not offered as a proof');

        $this->sendJson('DELETE', '/api/auth/mfa/passkeys/'.$this->passkeyIds()[0]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->sendJson('DELETE', '/api/auth/mfa/authenticator');
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'with no key left, the password alone opens the account again');
    }

    /** The one key that still answers is the last factor, whatever keys of the other name are listed beside it. */
    public function testTheLastPasskeyThatStillWorksIsNotRemovedBesideOnesThatDoNot(): void
    {
        $this->withPasskeyLeftBehind('someone@twes.local');
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator('https://'.self::TAILNET, self::TAILNET))->register($this->json())]);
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

    public function testAPasskeyThatWorksOnlyElsewhereDoesNotSignInAlone(): void
    {
        $this->em()->persist(new Setting(SettingAddress::platform(), PasskeySignInSettings::ALLOWED, true, self::heldNow()));
        $this->em()->flush();
        $this->withPasskeyLeftBehind('someone@twes.local');

        $this->sendJson('PUT', '/api/auth/mfa/passkey-sign-in', ['enabled' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(PasskeySignInRefused::NEEDS_PASSKEY, $this->json()['error'] ?? null);
    }

    public function testGoingBackToTheDefaultIsRefusedAsAChangeIs(): void
    {
        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => true]);
        self::assertResponseIsSuccessful();
        $this->signOut();

        // A passkey made on the Tailscale name, the account's only factor: moving back would leave it with none.
        $this->createUser('someone@twes.local', self::PASSWORD);
        $this->login('someone@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Phone', 'credential' => (new FakeAuthenticator('https://'.self::TAILNET, self::TAILNET))->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        try {
            static::getContainer()->get(ChangeSettings::class)->reset(new SettingContext(), PasskeyHostSettings::ON_TAILNET_NAME, SettingLevel::Platform, null);
            self::fail('going back would leave an account with no second factor');
        } catch (InvalidSettingValue $refused) {
            self::assertSame([PasskeyHostSettings::ON_TAILNET_NAME], array_keys($refused->refusals));
            self::assertSame(PasskeysFollowTheirName::PASSKEY_ONLY_FACTOR, $refused->refusals[PasskeyHostSettings::ON_TAILNET_NAME]->reason);
        }

        // The platform page's « Réinitialiser » is refused the same way, on the setting's own field.
        $this->signOut();
        $this->login('op@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $version = $this->em()->getConnection()->fetchOne("SELECT version FROM setting WHERE level = 'platform' AND key = ?", [PasskeyHostSettings::ON_TAILNET_NAME]);
        self::assertIsInt($version);
        $this->sendJson('DELETE', self::SETTING.'?version='.$version);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => PasskeyHostSettings::ON_TAILNET_NAME, 'reason' => PasskeysFollowTheirName::PASSKEY_ONLY_FACTOR, 'params' => ['count' => 1]]], $this->refusals());
    }

    /** Signed in, just proved, with an app and a passkey made on the name the installation has left since. */
    private function withPasskeyLeftBehind(string $email): void
    {
        $this->withPasskey($email, new FakeAuthenticator(), authenticatorApp: true, company: $this->createCompany('Acme'));
        $this->signOut();
        $this->asOperator();
        $this->sendJson('PUT', self::SETTING, ['value' => true]);
        self::assertResponseIsSuccessful();
        $this->signOut();
        $this->login($email, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
    }

    /** @return list<string> the signed-in account's passkeys, oldest first */
    private function passkeyIds(): array
    {
        $this->getJson('/api/auth/mfa/passkeys');

        return array_map(static fn (mixed $p): string => \is_array($p) && \is_string($p['id'] ?? null) ? $p['id'] : '', array_values($this->arrayAt($this->json(), 'passkeys')));
    }

    private function signOut(): void
    {
        $this->client->getCookieJar()->clear();
    }

    private function asOperator(): void
    {
        $this->createUser('op@twes.local', self::PASSWORD, operator: true, authenticator: true);
        $this->login('op@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
    }

    private function withPasskey(string $email, FakeAuthenticator $authenticator, bool $authenticatorApp, ?Company $company = null): void
    {
        // A clerk: an owner reached over Tailscale carries a second factor whatever the company says.
        $this->createUser($email, self::PASSWORD, $company, ['customer.read'], 'Clerk', authenticator: $authenticatorApp ?: null);
        $this->login($email, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/mfa/passkeys/options', null);
        $this->postJson('/api/auth/mfa/passkeys', ['name' => 'Laptop', 'credential' => $authenticator->register($this->json())]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /** @return array<string, mixed> */
    private function requestOptions(): array
    {
        $this->postJson('/api/auth/mfa/passkey-login/options', null);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return list<mixed> each listed passkey's « elsewhere », in the list's order */
    private function elsewhere(): array
    {
        return array_map(static fn (mixed $p): mixed => \is_array($p) ? $p['elsewhere'] ?? null : null, array_values($this->arrayAt($this->json(), 'passkeys')));
    }

    /** @return mixed what /api/health says of passkeys */
    private function healthPasskeys(): mixed
    {
        $this->client->request('GET', '/api/health', server: ['HTTP_ACCEPT' => 'application/json']);

        return $this->json()['passkeys'] ?? null;
    }
}
