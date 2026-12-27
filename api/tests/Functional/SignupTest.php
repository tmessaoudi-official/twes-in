<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\PlatformSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\SignupRepository;
use App\Tenancy\Infrastructure\Signup\SignupAsked;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * Public signup (docs/SPEC.md § 3 Auth, onboarding): closed until an operator opens it, an address first, a mailed link,
 * and the answer never says whether the address already has an account. Every request here is logged out.
 */
final class SignupTest extends ApiTestCase
{
    private const string ADDRESS = 'new@twes.local';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBuiltInRoles();
    }

    public function testSignupIsClosedUntilAnOperatorOpensIt(): void
    {
        $this->getJson('/api/signup');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['enabled']);

        $this->postJson('/api/signup', ['email' => self::ADDRESS]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertEmailCount(0);
    }

    public function testAnOpenSignupSaysSoAndNamesTheCountriesACompanyMayBeIn(): void
    {
        $this->openSignup();

        $this->getJson('/api/signup');

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['enabled']);
        self::assertSame(['FR', 'TN'], $this->json()['countries']);
    }

    public function testAnAddressIsMailedALinkThatDescribesIt(): void
    {
        $this->openSignup();

        $this->postJson('/api/signup', ['email' => self::ADDRESS, 'locale' => 'en']);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $html = $this->lastMailTo(self::ADDRESS);
        // The count chooses the noun's form, one of the two the text gives (app.signup.valid_for, PT24H).
        self::assertStringContainsString('This link is valid for 24 hours and works once.', $html);
        self::assertStringNotContainsString('|', $html);
        $token = self::tokenIn($html);

        $this->getJson('/api/signup/'.$token);
        self::assertResponseIsSuccessful();
        self::assertSame(self::ADDRESS, $this->json()['email']);
    }

    public function testTheRequestOnlyQueuesTheAskAndTheWorkerMakesTheLinkAndMailsIt(): void
    {
        // Audit D-1, as for a forgotten password: an address with an account must not be told by the time the answer
        // takes, so the request queues the same ask for every address and the link is made where nobody times it.
        $this->openSignup();
        $this->postJson('/api/signup', ['email' => self::ADDRESS, 'locale' => 'en']);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        self::assertEquals([new SignupAsked(self::ADDRESS, 'en')], $this->queued());
        $signups = static::getContainer()->get(SignupRepository::class);
        self::assertNull($signups->openFor(Email::fromString(self::ADDRESS)), 'no link yet');
        self::assertEmailCount(0);

        self::assertSame(1, $this->deliverQueued());

        self::assertNotNull(static::getContainer()->get(SignupRepository::class)->openFor(Email::fromString(self::ADDRESS)));
        self::assertEmailCount(1);
    }

    public function testAnAddressWithAnAccountIsQueuedAsAnyOtherIs(): void
    {
        $this->openSignup();
        $this->createUser('taken@twes.local', 'password-1234');
        $this->postJson('/api/signup', ['email' => 'Taken@twes.local']);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        self::assertEquals([new SignupAsked('taken@twes.local', null)], $this->queued());
        self::assertEmailCount(0);
    }

    public function testAnAddressWithAnAccountGetsTheSameAnswerAndNoLink(): void
    {
        $this->openSignup();
        $this->postJson('/api/signup', ['email' => self::ADDRESS]);
        $fresh = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()];

        $this->createUser('taken@twes.local', 'password-1234');
        $this->postJson('/api/signup', ['email' => 'Taken@twes.local']);

        self::assertSame($fresh, [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()]);
        $html = $this->lastMailTo('taken@twes.local');
        self::assertDoesNotMatchRegularExpression('#/signup/[0-9a-f]{64}#', $html, 'an account is never offered a second one');
    }

    public function testAMalformedAddressIsUnprocessable(): void
    {
        $this->openSignup();

        // The last two pass the shared address rule and are refused by the account's own, as PHP's filter reads one.
        foreach (['not an address', 'owner@exemple', 'é@exemple.tn', 'owner..shop@exemple.tn', '.owner@exemple.tn'] as $email) {
            $this->postJson('/api/signup', ['email' => $email]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $email);
            self::assertSame(['invalid_email', []], $this->refusalOf('email'), $email);
        }
        self::assertEmailCount(0);
    }

    public function testFinishingMakesTheAccountAndACompanyWaitingForApproval(): void
    {
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(Company::STATUS_PENDING, $this->json()['companyStatus']);
        self::assertSame(['signup.completed'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE action LIKE 'signup.%'"));

        // Finishing starts no session; the new owner signs in, and the company waits.
        $this->login(self::ADDRESS, 'a-long-enough-password');
        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        $company = $this->section($this->json(), 'company');
        self::assertSame('Nouvelle Société', $company['name']);
        self::assertSame(Company::STATUS_PENDING, $company['status']);
        self::assertSame('owner', $company['role']);
        self::assertSame('TND', $company['currency']);
        self::assertSame('Africa/Tunis', $company['timezone']);
        $this->getJson('/api/companies/'.$this->stringAt($company, 'id').'/profile');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** A company waiting for approval rings each operator's bell, naming it: nobody saw it until a reload of /platform. */
    public function testACompanyWaitingForApprovalTellsTheOperators(): void
    {
        $operator = $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $told = $this->em()->getConnection()->fetchAllAssociative('SELECT recipient_id, payload FROM inbox_item WHERE type = ?', ['signup.awaiting_approval']);
        self::assertCount(1, $told);
        self::assertSame($operator->getId()->toRfc4122(), $told[0]['recipient_id']);
        self::assertIsString($told[0]['payload']);
        $payload = json_decode($told[0]['payload'], true);
        self::assertIsArray($payload);
        self::assertSame(['company' => 'Nouvelle Société', 'email' => self::ADDRESS], array_intersect_key($payload, ['company' => true, 'email' => true]));
    }

    public function testTheOperatorsAreToldWithinTheSignupsOwnUnit(): void
    {
        $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->openSignup();
        $token = $this->requestALink();
        $this->inboxDown();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        // Refused whole, never « made, answer lost »: no account and no company are left behind, and the link still works.
        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM "user" WHERE email = ?', [self::ADDRESS]));
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM company WHERE name = 'Nouvelle Société'"));
    }

    public function testACompanyOpenAtOnceTellsNoOperator(): void
    {
        $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->openSignup();
        $this->setPlatform(PlatformSettings::SIGNUP_APPROVAL_REQUIRED, false);
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM inbox_item WHERE type = ?', ['signup.awaiting_approval']));
    }

    public function testWithoutApprovalTheCompanyIsActiveAtOnce(): void
    {
        $this->openSignup();
        $this->setPlatform(PlatformSettings::SIGNUP_APPROVAL_REQUIRED, false);
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(Company::STATUS_ACTIVE, $this->json()['companyStatus']);
        $this->login(self::ADDRESS, 'a-long-enough-password');
        $this->getJson('/api/auth/me');
        $this->getJson('/api/companies/'.$this->stringAt($this->section($this->json(), 'company'), 'id').'/profile');
        self::assertResponseIsSuccessful();
    }

    public function testALinkIsUsedOnce(): void
    {
        $this->openSignup();
        $token = $this->requestALink();
        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['companyName' => 'Another']));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson('/api/signup/'.$token);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnUnknownOrMalformedLinkIsNotFound(): void
    {
        $this->openSignup();

        $this->getJson('/api/signup/'.str_repeat('a', 64));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson('/api/signup/not-a-token/complete', $this->finish());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedFinishes(): iterable
    {
        yield 'a country with no fiscal preset' => [['countryCode' => 'ZZ']];
        yield 'a short password' => [['password' => 'short']];
        yield 'a blank name' => [['displayName' => ' ']];
        yield 'a name of a no-break space' => [['displayName' => "\u{00A0}"]];
        yield 'a blank company name' => [['companyName' => '']];
        yield 'a company name of a no-break space' => [['companyName' => "\u{00A0}"]];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedFinishes')]
    public function testARefusedFinishMakesNothingAndLeavesTheLinkUsable(array $change): void
    {
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish($change));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM \"user\" WHERE email = 'new@twes.local'"));
        $this->getJson('/api/signup/'.$token);
        self::assertResponseIsSuccessful();
    }

    public function testAPasswordTooShortOrTooLongIsRefusedWithItsReason(): void
    {
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['password' => 'short']));
        self::assertSame(['password_too_short', ['min' => 12]], $this->refusalOf('password'));

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['password' => str_repeat('é', 2049)]));
        self::assertSame(['password_too_long', []], $this->refusalOf('password'));
    }

    /**
     * A link is not spent by a refused finish, so it could otherwise ask, without end, which company names are taken.
     * Ten tries a quarter of an hour from one address, then even a right one waits.
     */
    public function testFinishingIsPacedPerClient(): void
    {
        $this->openSignup();
        $token = $this->requestALink();
        for ($i = 0; $i < 10; ++$i) {
            $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['countryCode' => 'ZZ']));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(900);
        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM \"user\" WHERE email = 'new@twes.local'"));
    }

    public function testATakenCompanyNameIsRefused(): void
    {
        $this->openSignup();
        $this->createCompany('Nouvelle Société');
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'companyName', 'reason' => 'company_name_taken', 'params' => []]], $this->refusals(), 'said under the company name, which is what to change');
    }

    public function testACountryTheInstallationCannotServeIsRefusedOnItsField(): void
    {
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['countryCode' => 'ZZ']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'countryCode', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals(), 'a country no fiscal preset serves');
    }

    /** Nobody can move it afterwards: a zone typed, or a traveller's browser's, dated the company's documents for good. */
    public function testTheCompanyKeepsItsCountrysZoneNeverTheBrowsers(): void
    {
        $this->openSignup();
        $token = $this->requestALink();

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish(['countryCode' => 'FR', 'timezone' => 'Asia/Tokyo']));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Europe/Paris', $this->em()->getConnection()->fetchOne("SELECT timezone FROM company WHERE name = 'Nouvelle Société'"));
    }

    public function testClosingSignupClosesTheLinksAlreadySent(): void
    {
        $this->openSignup();
        $token = $this->requestALink();
        $this->setPlatform(PlatformSettings::SIGNUP_ENABLED, false);

        $this->getJson('/api/signup/'.$token);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnAddressThatGainedAnAccountMeanwhileCannotUseItsLink(): void
    {
        $this->openSignup();
        $token = $this->requestALink();
        $this->createUser(self::ADDRESS, 'someone-elses-password');

        $this->postJson('/api/signup/'.$token.'/complete', $this->finish());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->login(self::ADDRESS, 'someone-elses-password');
        self::assertResponseIsSuccessful();
    }

    public function testOneAddressIsMailedOnceInAWindowWithTheSameAnswer(): void
    {
        $this->openSignup();
        $this->postJson('/api/signup', ['email' => self::ADDRESS]);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $this->deliverQueued();
        self::assertEmailCount(1);
        $mark = self::mailMark();

        $this->postJson('/api/signup', ['email' => self::ADDRESS]);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        self::assertSame(0, $this->deliverQueued(), 'nothing queued past the address budget');
        self::assertSame([], self::mailsSince($mark));
    }

    public function testOneClientAsksForAFewLinksAndIsThenTurnedAway(): void
    {
        $this->openSignup();
        for ($i = 1; $i <= 5; ++$i) {
            $this->postJson('/api/signup', ['email' => \sprintf('person%d@twes.local', $i)]);
            self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        }

        $this->postJson('/api/signup', ['email' => 'person6@twes.local']);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(3600);
        self::assertEmailCount(0);
    }

    private function openSignup(): void
    {
        $this->setPlatform(PlatformSettings::SIGNUP_ENABLED, true);
    }

    private function setPlatform(string $key, bool $value): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), $key, SettingLevel::Platform, $value, null);
    }

    private function requestALink(): string
    {
        $this->postJson('/api/signup', ['email' => self::ADDRESS]);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);

        return self::tokenIn($this->lastMailTo(self::ADDRESS));
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function finish(array $change = []): array
    {
        return array_replace([
            'displayName' => 'Nadia',
            'password' => 'a-long-enough-password',
            'companyName' => 'Nouvelle Société',
            'countryCode' => 'TN',
        ], $change);
    }

    /** The worker's part first: the request only queued the ask. */
    private function lastMailTo(string $address): string
    {
        $this->deliverQueued();
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        self::assertSame($address, $message->getTo()[0]->getAddress());

        return (string) $message->getHtmlBody();
    }

    /** The raw token exists only in the mail. */
    private static function tokenIn(string $html): string
    {
        $found = [];
        if (1 !== preg_match('#/signup/([0-9a-f]{64})#', $html, $found)) {
            self::fail('the signup mail carries no usable link');
        }

        return $found[1];
    }
}
