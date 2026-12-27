<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * The locked customer screen holds the whole sign-in, not one tab (docs/SPEC.md § 7, 2026-10-06 19:44): while it is on,
 * the session answers only what the screen reads and the way out, so another tab, a new one or a direct call gets
 * nothing else until the clerk proves who they are again.
 */
final class CustomerScreenLockTest extends ApiTestCase
{
    private const string LOCK = '/api/auth/customer-screen';
    private const string PASSWORD = 'password-1234';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('clerk@twes.local', self::PASSWORD, $this->company, ['company.read', 'customer.read', 'product.read'], 'clerk');
        $this->login('clerk@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    public function testWhileLockedOnlyTheScreenAndTheWayOutAnswer(): void
    {
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful('unlocked, the clerk reads their customers');

        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame($this->company->getId()->toRfc4122(), $this->json()['customerScreenCompanyId'] ?? null, 'every tab learns it from who it is');
        $this->getJson($this->companyPath().'/customer-screen/products?q=x');
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/establishments');
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/settings?chain=presentation');
        self::assertResponseIsSuccessful();

        foreach ([
            ['GET', $this->companyPath().'/customers'],
            ['GET', $this->companyPath().'/settings'],
            ['GET', '/api/me/companies'],
            ['POST', $this->companyPath().'/customer-screen/lock'],
        ] as [$method, $path]) {
            $this->sendJson($method, $path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, "$method $path");
            self::assertSame('customer_screen_locked', $this->json()['error'] ?? null, "$method $path");
        }
    }

    /** The screen shows its company's own words after a reload, and a held browser keeps what a signed-out one may ask. */
    public function testWhileLockedTheCompanysWordsAndWhatAnyoneMayAskStillAnswer(): void
    {
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson($this->companyPath().'/texts/fr');
        self::assertResponseIsSuccessful();
        $this->assertWhatAnyoneMayAskAnswers();

        foreach (['GET' => '/texts/fr/catalogue', 'PUT' => '/texts/fr/screens/app.title'] as $method => $path) {
            $this->sendJson($method, $this->companyPath().$path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
            self::assertSame('customer_screen_locked', $this->json()['error'] ?? null, $path);
        }
        $other = $this->createCompany('Other');
        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/texts/fr');
        self::assertSame('customer_screen_locked', $this->json()['error'] ?? null, 'the words of the company it shows alone');
    }

    public function testAPathSpelledWithPercentEscapesIsHeldToo(): void
    {
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $id = $this->company->getId()->toRfc4122();

        foreach (['/%61pi/companies/'.$id.'/customers', '/api/companies/%'.bin2hex($id[0]).substr($id, 1).'/customers', '/api/me/%63ompanies'] as $path) {
            $this->getJson($path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
            self::assertSame('customer_screen_locked', $this->json()['error'] ?? null, $path);
        }
    }

    public function testTheLockHoldsTheScreenToItsOwnCompany(): void
    {
        $other = $this->createCompany('Other');
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/customer-screen/products?q=x');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testOnlyACompanyOfThePersonIsLockedOnto(): void
    {
        $stranger = $this->createCompany('Stranger');

        $this->postJson('/api/companies/'.$stranger->getId()->toRfc4122().'/customer-screen/lock', null);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful('a refused lock locks nothing');
    }

    /** The way out asked again once its answer was lost finds nothing holding the sign-in: it is out, nothing to prove. */
    public function testLeavingSentAgainAsksNoSecondProof(): void
    {
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->sendJson('DELETE', self::LOCK);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful();
    }

    /**
     * A customer in front of the screen is never asked for the clerk's password, and nothing they could type would be
     * taken: the hold itself stands for the company's proof, which a clerk of two companies gave to open the screen.
     */
    public function testAHeldScreenOutlastsTheCompanysProofAndLeavingItAsksForThatProofAgain(): void
    {
        $other = $this->createCompany('Other');
        $clerk = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('clerk@twes.local')]);
        self::assertNotNull($clerk);
        $this->addMembership($clerk, $other, Role::OWNER);
        $this->login('clerk@twes.local', self::PASSWORD);
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful('the sign-in opened this company, so it is proved');
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->moveClock('+31 minutes');

        $this->getJson($this->companyPath().'/customer-screen/products?q=x');
        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        self::assertNull($this->json()['companyProof'], 'nor does the page ask for it');

        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('company_proof_required', $this->stringAt($this->json(), 'detail'), 'the hold left no lapsed proof standing');
    }

    public function testLeavingTakesAFreshProofAndSpendsIt(): void
    {
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'no proof yet');
        self::assertSame('step_up_required', $this->json()['error'] ?? null);

        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful('left, the clerk has the app again');
        $this->getJson('/api/auth/me');
        self::assertArrayHasKey('customerScreenCompanyId', $this->json());
        self::assertNull($this->json()['customerScreenCompanyId']);

        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'the proof that let them out once is spent');
    }

    /** A proof given for something else before the screen was turned to the customer does not let them out of it. */
    public function testAProofGivenBeforeTheScreenWasLockedDoesNotOpenIt(): void
    {
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->sendJson('DELETE', self::LOCK);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null);
        $this->getJson($this->companyPath().'/customers');
        self::assertSame('customer_screen_locked', $this->json()['error'] ?? null, 'still held');
        $this->stepUp(self::PASSWORD);
        $this->sendJson('DELETE', self::LOCK);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'proved again, the clerk is out');
    }

    public function testTheLockedScreenNamesItsCompanyAndShowsItsLogoAndChangesNothingOfIt(): void
    {
        // Audit 2026-10-06 V-33: a window facing customers carries the company's name and logo, the ones printed on
        // every document the customer already holds; under the lock it reads them and nothing more of the company.
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $logo = static::getContainer()->get(CompanyLogo::class)->set($this->company, 'logo.png', $png, null);
        $this->postJson($this->companyPath().'/customer-screen/lock', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson('/api/auth/me');
        $company = $this->json()['company'] ?? null;
        self::assertIsArray($company);
        self::assertSame('Acme', $company['name'] ?? null);
        self::assertSame($logo->getFile()->getId()->toRfc4122(), $company['logoVersion'] ?? null);
        $this->client->request('GET', $this->companyPath().'/logo');
        self::assertResponseIsSuccessful();
        self::assertSame($png, $this->client->getResponse()->getContent());

        foreach (['POST', 'DELETE'] as $method) {
            $this->sendJson($method, $this->companyPath().'/logo');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, "$method logo");
        }
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
