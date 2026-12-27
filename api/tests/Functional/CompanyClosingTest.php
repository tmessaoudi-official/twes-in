<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Application\Closing\RemoveClosedCompanies;
use App\Tenancy\Application\Closing\TellClosedCompaniesNearRemoval;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use App\Tenancy\Infrastructure\Http\ClosedCompanyListener;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * The owner closes the company (docs/plans/threat-model.plan.md, Decisions Log 2026-10-13 12:36 to 14:53). It stops
 * working at once: its members still read it and take its books, by GET and nothing else, until the end of the year it
 * closed plus the years its country keeps records; within the days the platform sets (7 by default) the owner reopens
 * it, after them the closing is final. Nothing an operator does reopens it.
 */
final class CompanyClosingTest extends ApiTestCase
{
    use RouteSweep;

    private const string PASSWORD = 'password-1234';

    private Company $company;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->owner = $this->createUser('owner@twes.local', self::PASSWORD, $this->company);
    }

    public function testNothingHappensUntilTheOwnerProvesWhoTheyAreAgain(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);

        $this->postJson($this->path().'/close-down', []);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertSame(Company::STATUS_ACTIVE, $this->companyStatus());
    }

    public function testOnlyTheOwnerClosesIt(): void
    {
        $this->createUser('manager@twes.local', self::PASSWORD, $this->company, ['*'], 'manager');
        $this->login('manager@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->postJson($this->path().'/close-down', []);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('owner_only', $this->stringAt($this->json(), 'error'));
        self::assertSame(Company::STATUS_ACTIVE, $this->companyStatus());
    }

    /**
     * An unpaid subscription keeps its owner from working, never from stopping: a shop that has ceased trading would
     * otherwise have to pay to close, or stay locked out with its company open.
     */
    #[DataProvider('unpaidModes')]
    public function testAnOwnerLockedOutByAnUnpaidSubscriptionStillClosesItDown(string $mode, string $refusal): void
    {
        $this->em()->getConnection()->executeStatement("INSERT INTO subscription (id, company_id, period_count, period_unit, paid_until, grace_days, unpaid_mode, created_at, updated_at) VALUES (gen_random_uuid(), ?, 1, 'month', '2020-01-31', 0, ?, ?, ?)", [$this->company->getId()->toRfc4122(), $mode, self::apiNow(), self::apiNow()]);
        $this->login('owner@twes.local', self::PASSWORD);
        $this->postJson($this->path().'/customers', ['number' => 'CLI-0002', 'kind' => 'individual', 'name' => 'Sonia Ben Ali', 'taxRegime' => 'standard', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString($refusal, $this->stringAt($this->json(), 'detail'), 'the subscription does refuse its work');

        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path().'/close-down', []);

        self::assertResponseIsSuccessful();
        self::assertSame(Company::STATUS_CLOSED, $this->companyStatus());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unpaidModes(): iterable
    {
        yield 'locked' => ['locked', 'subscription_locked'];
        yield 'read only' => ['read_only', 'subscription_read_only'];
    }

    public function testThroughTheLockStillOnlyTheOwnerClosesIt(): void
    {
        $this->em()->getConnection()->executeStatement("INSERT INTO subscription (id, company_id, period_count, period_unit, paid_until, grace_days, unpaid_mode, created_at, updated_at) VALUES (gen_random_uuid(), ?, 1, 'month', '2020-01-31', 0, 'locked', ?, ?)", [$this->company->getId()->toRfc4122(), self::apiNow(), self::apiNow()]);
        $this->createUser('manager@twes.local', self::PASSWORD, $this->company, ['*'], 'manager');
        $this->login('manager@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->postJson($this->path().'/close-down', []);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(Company::STATUS_ACTIVE, $this->companyStatus());
    }

    /**
     * A company the operator suspended or has not yet approved is the operator's to close: its owner meets the same 404
     * as anywhere in it, whether or not they proved who they are, since nobody proves it only to be told no.
     */
    #[DataProvider('companiesNotWorking')]
    public function testACompanyNotWorkingIsNotClosedByItsOwner(string $status, bool $proved): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        if ($proved) {
            $this->stepUp(self::PASSWORD);
        }
        $this->em()->getConnection()->executeStatement('UPDATE company SET status = ? WHERE id = ?', [$status, $this->company->getId()->toRfc4122()]);

        $this->postJson($this->path().'/close-down', []);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame($status, $this->companyStatus());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function companiesNotWorking(): iterable
    {
        foreach (self::proofOrNone() as $proof => [$proved]) {
            yield "suspended, $proof" => [Company::STATUS_SUSPENDED, $proved];
            yield "pending, $proof" => [Company::STATUS_PENDING, $proved];
        }
    }

    public function testClosingKeepsItUntilTheEndOfTheYearItClosedPlusItsCountrysYears(): void
    {
        $invitation = new Invitation($this->company, Email::fromString('later@twes.local'), $this->role(Role::OWNER), InvitationToken::generate(), self::heldNow(), new \DateInterval('P7D'), $this->owner);
        $grant = new SupportGrant($this->company, $this->owner, 24, self::heldNow());
        $this->em()->persist($invitation);
        $this->em()->persist($grant);
        $this->em()->flush();

        $this->closeDown();

        $body = $this->json();
        $year = (int) substr(self::dayOf($this->company), 0, 4);
        self::assertSame(($year + 10).'-12-31', $this->stringAt($body, 'retainUntil'), 'Tunisia keeps every document ten years');
        self::assertEqualsWithDelta(self::heldNow()->modify('+7 days')->getTimestamp(), (new \DateTimeImmutable($this->stringAt($body, 'reopenUntil')))->getTimestamp(), 60);
        self::assertSame(Company::STATUS_CLOSED, $this->companyStatus());
        self::assertSame(1, $this->journalCount('company.closed_down'));
        foreach (['invitation.withdrawn' => $invitation->getId(), 'support_access.ended' => $grant->getId()] as $action => $ended) {
            self::assertSame(
                [['entity_id' => $ended->toRfc4122(), 'actor_user_id' => $this->owner->getId()->toRfc4122()]],
                $this->em()->getConnection()->fetchAllAssociative('SELECT entity_id::text, actor_user_id::text FROM audit_log WHERE action = ? AND company_id = ?', [$action, $this->company->getId()->toRfc4122()]),
                $action,
            );
        }
        self::assertSame(0, $this->numberOf('SELECT COUNT(*) FROM invitation WHERE company_id = ? AND accepted_at IS NULL'), 'an open invitation would let someone in');
        self::assertSame(1, $this->numberOf('SELECT COUNT(*) FROM support_grant WHERE company_id = ? AND ended_at IS NOT NULL'), 'support ends with it');
    }

    /** Everyone else working there finds out from the bell or a mail, not from a refused save: closing and reopening alike. */
    public function testTheOtherMembersAreToldTheCompanyClosedAndThatItReopened(): void
    {
        $clerk = $this->createUser('clerk@twes.local', self::PASSWORD, $this->company, ['sale.write'], 'clerk');

        $this->closeDown();
        $closed = $this->json();
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseIsSuccessful();

        $told = $this->em()->getConnection()->fetchAllAssociative(
            "SELECT recipient_id, company_id, type, payload FROM inbox_item WHERE type LIKE 'company.%' ORDER BY created_at, type",
        );
        self::assertSame(['company.closed_down', 'company.reopened'], array_column($told, 'type'));
        self::assertSame([$clerk->getId()->toRfc4122(), $clerk->getId()->toRfc4122()], array_column($told, 'recipient_id'), 'the owner who did it is not told');
        self::assertSame($this->company->getId()->toRfc4122(), $told[0]['company_id']);
        $zone = new \DateTimeZone('Africa/Tunis');
        self::assertSame([
            'company' => 'Acme',
            'by' => 'Owner',
            'reopen_until' => (new \DateTimeImmutable($this->stringAt($closed, 'reopenUntil')))->setTimezone($zone)->format('Y-m-d H:i'),
            'retain_until' => $this->stringAt($closed, 'retainUntil'),
        ], json_decode($this->stringAt($told[0], 'payload'), true, 4, \JSON_THROW_ON_ERROR));
        self::assertSame(['company' => 'Acme', 'by' => 'Owner'], json_decode($this->stringAt($told[1], 'payload'), true, 4, \JSON_THROW_ON_ERROR));
    }

    /**
     * Its owners are told once, some days ahead, that everything goes for good, while its books can still be taken: not
     * years ahead, and not on the night it goes.
     */
    public function testTheOwnersAreToldOnceBeforeAClosedCompanyIsRemoved(): void
    {
        $this->createUser('clerk@twes.local', self::PASSWORD, $this->company, ['sale.write'], 'clerk');
        $operator = $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        $this->closeDown();
        $tell = static::getContainer()->get(TellClosedCompaniesNearRemoval::class);
        self::assertSame(0, $tell->handle(), 'years ahead');

        // The removal notice counts from the application clock's own day, UTC, not a company's.
        $soon = self::heldNow()->setTimezone(new \DateTimeZone('UTC'))->modify('today')->modify('+29 days')->format('Y-m-d');
        $this->em()->getConnection()->executeStatement('UPDATE company SET retain_until = ? WHERE id = ?', [$soon, $this->company->getId()->toRfc4122()]);
        $version = $this->em()->getConnection()->fetchOne('SELECT version FROM company WHERE id = ?', [$this->company->getId()->toRfc4122()]);

        self::assertSame(1, $tell->handle());
        self::assertSame(0, $tell->handle(), 'told once');
        self::assertSame($version, $this->em()->getConnection()->fetchOne('SELECT version FROM company WHERE id = ?', [$this->company->getId()->toRfc4122()]), 'telling is no change to the company');

        $told = $this->em()->getConnection()->fetchAllAssociative("SELECT recipient_id, company_id, payload FROM inbox_item WHERE type = 'company.removal_near'");
        self::assertCount(1, $told, 'its owner, not the clerk');
        self::assertSame($this->owner->getId()->toRfc4122(), $told[0]['recipient_id']);
        self::assertSame($this->company->getId()->toRfc4122(), $told[0]['company_id']);
        self::assertSame(['company' => 'Acme', 'retain_until' => $soon], json_decode($this->stringAt($told[0], 'payload'), true, 4, \JSON_THROW_ON_ERROR));

        $platform = $this->em()->getConnection()->fetchAllAssociative("SELECT recipient_id, company_id, payload FROM inbox_item WHERE type = 'company.removal_due'");
        self::assertCount(1, $platform, 'the operator, who may set a copy aside');
        self::assertSame($operator->getId()->toRfc4122(), $platform[0]['recipient_id']);
        self::assertNull($platform[0]['company_id']);
        self::assertSame(['company' => 'Acme', 'retain_until' => $soon], json_decode($this->stringAt($platform[0], 'payload'), true, 4, \JSON_THROW_ON_ERROR));
    }

    /**
     * An installation switched off for months, or a night the telling failed: the last day kept is past and nobody was
     * told. The company is not removed that night: its owners are told, and it is kept the whole notice from that day.
     */
    public function testAClosedCompanyNobodyWasToldOfIsToldAndKeptTheNoticeBeforeItGoes(): void
    {
        $this->closeDown();
        $id = $this->company->getId()->toRfc4122();
        $connection = $this->em()->getConnection();
        // The removal notice counts from the application clock's own day, UTC, not a company's.
        $today = self::heldNow()->setTimezone(new \DateTimeZone('UTC'))->modify('today');
        $connection->executeStatement('UPDATE company SET retain_until = ? WHERE id = ?', [$today->modify('-90 days')->format('Y-m-d'), $id]);
        $remove = static::getContainer()->get(RemoveClosedCompanies::class);

        self::assertSame(0, $remove->handle(), 'never untold');
        self::assertSame(1, static::getContainer()->get(TellClosedCompaniesNearRemoval::class)->handle());

        $until = $today->modify('+29 days')->format('Y-m-d');
        self::assertSame($until, $connection->fetchOne('SELECT retain_until FROM company WHERE id = ?', [$id]));
        $payload = $connection->fetchOne("SELECT payload FROM inbox_item WHERE type = 'company.removal_near'");
        self::assertIsString($payload);
        self::assertSame(['company' => 'Acme', 'retain_until' => $until], json_decode($payload, true, 4, \JSON_THROW_ON_ERROR));
        self::assertSame(0, $remove->handle(), 'its owners have the days they were told');

        $connection->executeStatement('UPDATE company SET retain_until = ? WHERE id = ?', [$today->modify('-1 day')->format('Y-m-d'), $id]);
        self::assertSame(1, $remove->handle());
    }

    /** The session says until when the company is kept and its closing may be taken back, which the page it lands on shows. */
    public function testTheSessionSaysUntilWhenItIsKeptAndMayBeReopened(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        $this->client->request('GET', '/api/auth/me');
        self::assertArrayHasKey('closing', $this->sessionCompany());
        self::assertNull($this->sessionCompany()['closing'], 'a working company has no closing');

        $this->closeDown();
        $closed = $this->json();
        $this->client->request('GET', '/api/auth/me');

        self::assertResponseIsSuccessful();
        self::assertSame(['retainUntil' => $this->stringAt($closed, 'retainUntil'), 'reopenUntil' => $this->stringAt($closed, 'reopenUntil')], $this->sessionCompany()['closing']);
    }

    /** The screens offer what the session says may be done, so a closed company's says only what it still grants. */
    public function testTheSessionOffersAClosedCompanysMembersOnlyWhatItStillGrants(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        $this->client->request('GET', '/api/auth/me');
        self::assertSame(['*'], $this->sessionPermissions(), 'the owner holds everything in an open company');

        $this->closeDown();
        $this->client->request('GET', '/api/auth/me');

        $permissions = $this->sessionPermissions();
        self::assertContains('customer.read', $permissions);
        self::assertContains('accounting.export', $permissions);
        self::assertSame([], array_values(array_filter($permissions, fn (string $permission): bool => !$this->company->permitsWhileClosedDown($permission))));
    }

    /** The account page closes a locked company from its waiting page, whichever company the person works in. */
    public function testThePersonsCompaniesSayWhatTheirSubscriptionLetsThemDo(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        $access = function (): mixed {
            $this->getJson('/api/me/companies');
            self::assertResponseIsSuccessful();
            $company = array_values($this->json())[0] ?? null;
            self::assertIsArray($company);

            return $company['access'] ?? null;
        };
        self::assertSame('full', $access(), 'a company licensing does not manage');

        $this->em()->getConnection()->executeStatement("INSERT INTO subscription (id, company_id, period_count, period_unit, paid_until, grace_days, unpaid_mode, created_at, updated_at) VALUES (gen_random_uuid(), ?, 1, 'month', '2020-01-31', 0, 'locked', ?, ?)", [$this->company->getId()->toRfc4122(), self::apiNow(), self::apiNow()]);

        self::assertSame('locked', $access());
    }

    /** A lapsed subscription locks a working company out; a closed one pays for nothing, so its session says nothing of it. */
    public function testTheSessionOfAClosedCompanySaysNothingOfASubscriptionThatLapsed(): void
    {
        $this->closeDown();
        $this->em()->getConnection()->executeStatement("INSERT INTO subscription (id, company_id, period_count, period_unit, paid_until, grace_days, unpaid_mode, created_at, updated_at) VALUES (gen_random_uuid(), ?, 1, 'month', '2020-01-31', 0, 'locked', ?, ?)", [$this->company->getId()->toRfc4122(), self::apiNow(), self::apiNow()]);

        $this->client->request('GET', '/api/auth/me');

        self::assertSame('full', $this->sessionCompany()['access'], 'locked would send its members out of the application');
        self::assertNull($this->sessionCompany()['subscription']);
    }

    public function testAClosedCompanyIsReadAndItsBooksTakenButNothingChanges(): void
    {
        $this->closeDown();

        $this->client->request('GET', $this->path().'/customers');
        self::assertResponseIsSuccessful('the list reads');
        $this->exportFile($this->path().'/exports/sales-journal.csv?from=2026-09-01&to=2026-09-30');
        self::assertResponseIsSuccessful('the books are taken');

        $this->postJson($this->path().'/customers', ['number' => 'CLI-0002', 'kind' => 'individual', 'name' => 'Sonia Ben Ali', 'taxRegime' => 'standard', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('company_closed', $this->stringAt($this->json(), 'error'));
    }

    public function testAReadThatTakesMoreThanReadingIsRefusedToo(): void
    {
        $this->closeDown();

        $this->client->request('GET', $this->path().'/support-access');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('company_closed', (string) $this->client->getResponse()->getContent());
    }

    public function testAClosedCompanyPaysForNothingAndIsStillRead(): void
    {
        $this->closeDown();
        $this->em()->getConnection()->executeStatement("INSERT INTO subscription (id, company_id, period_count, period_unit, paid_until, grace_days, unpaid_mode, created_at, updated_at) VALUES (gen_random_uuid(), ?, 1, 'month', '2020-01-31', 0, 'locked', ?, ?)", [$this->company->getId()->toRfc4122(), self::apiNow(), self::apiNow()]);

        $this->client->request('GET', $this->path().'/customers');

        self::assertResponseIsSuccessful('a lapsed subscription locks out a working company, never one kept for its records');
    }

    public function testEveryRouteThatWouldChangeAClosedCompanyIsRefused(): void
    {
        $this->closeDown();

        $router = static::getContainer()->get(RouterInterface::class);
        $answered = [];
        $swept = 0;
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($route->getPath(), '/api/companies/{companyId}') || \in_array($name, ClosedCompanyListener::PASSING_ROUTES, true)) {
                continue;
            }
            $path = self::pathOf($router, $name, $route, ['companyId' => $this->company->getId()->toRfc4122()]);
            foreach (self::methodsOf($route) as $method) {
                if ('GET' === $method) {
                    continue;
                }
                ++$swept;
                $this->sendJson($method, $path, []);
                $status = $this->client->getResponse()->getStatusCode();
                $body = json_decode((string) $this->client->getResponse()->getContent(), true);
                $error = \is_array($body) ? ($body['error'] ?? null) : null;
                if (Response::HTTP_FORBIDDEN !== $status || 'company_closed' !== $error) {
                    $answered[] = "$method $path ($name) answered $status";
                }
            }
        }

        self::assertGreaterThan(100, $swept, "the sweep reached $swept routes that write");
        self::assertSame([], $answered, 'these routes still act on a closed company');
    }

    public function testTheOwnerReopensItWithinTheDays(): void
    {
        $this->closeDown();

        $this->postJson($this->path().'/reopen', []);

        self::assertResponseIsSuccessful();
        self::assertSame(Company::STATUS_ACTIVE, $this->companyStatus());
        self::assertSame(1, $this->journalCount('company.reopened'));
        $this->postJson($this->path().'/customers', ['number' => 'CLI-0002', 'kind' => 'individual', 'name' => 'Sonia Ben Ali', 'taxRegime' => 'standard', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /** Said before a proof is asked: one given for a closing that is final would be asked for nothing. */
    #[DataProvider('proofOrNone')]
    public function testAfterTheDaysTheClosingIsFinal(bool $proved): void
    {
        $this->closeDown();
        $this->closedDaysAgo(8);
        if (!$proved) {
            $this->withoutProof(self::PASSWORD);
        }

        $this->postJson($this->path().'/reopen', []);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('reopen_period_over', $this->stringAt($this->json(), 'error'));
        self::assertSame(Company::STATUS_CLOSED, $this->companyStatus());
    }

    public function testTheDaysAreThePlatformsToSet(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'company.reopen_days', SettingLevel::Platform, 3, null);
        $this->closeDown();
        self::assertEqualsWithDelta(self::heldNow()->modify('+3 days')->getTimestamp(), (new \DateTimeImmutable($this->stringAt($this->json(), 'reopenUntil')))->getTimestamp(), 60);

        $this->closedDaysAgo(4);
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->closedDaysAgo(2);
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseIsSuccessful();
    }

    /** Every member was told until when: days changed since move no closing already made, for the refusal and the session alike. */
    public function testDaysChangedSinceMoveNoClosingAlreadyMade(): void
    {
        $this->closeDown();
        $promised = $this->stringAt($this->json(), 'reopenUntil');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'company.reopen_days', SettingLevel::Platform, 3, null);

        $this->client->request('GET', '/api/auth/me');
        $closing = $this->sessionCompany()['closing'];
        self::assertIsArray($closing);
        self::assertSame($promised, $closing['reopenUntil']);

        $this->closedDaysAgo(5);
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseIsSuccessful('within the days it was closed under');
    }

    /** One closed before the day was kept with it reads the days the platform sets, as it did. */
    public function testAClosingMadeBeforeItsDayWasKeptReadsThePlatformsDays(): void
    {
        $this->closeDown();
        $this->em()->getConnection()->executeStatement('UPDATE company SET reopen_until = NULL WHERE id = ?', [$this->company->getId()->toRfc4122()]);

        $this->closedDaysAgo(8);
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->closedDaysAgo(6);
        $this->postJson($this->path().'/reopen', []);
        self::assertResponseIsSuccessful();
    }

    /** The release before, started again on this schema, moves the closing alone: the next one has its own days. */
    public function testAClosingTheReleaseBeforeWroteDoesNotKeepTheDaysOfTheOneItTookBack(): void
    {
        $this->closeDown();
        $promised = new \DateTimeImmutable($this->stringAt($this->json(), 'reopenUntil'));
        foreach ([null, self::apiNow('+5 days')] as $closedAt) {
            $this->em()->getConnection()->executeStatement('UPDATE company SET closed_down_at = ? WHERE id = ?', [$closedAt, $this->company->getId()->toRfc4122()]);
        }

        $this->client->request('GET', '/api/auth/me');

        $closing = $this->sessionCompany()['closing'];
        self::assertIsArray($closing);
        self::assertIsString($closing['reopenUntil']);
        self::assertEquals($promised->modify('+5 days'), new \DateTimeImmutable($closing['reopenUntil']));
    }

    /**
     * The platform may keep a closed company longer than its country's law, never shorter; a company closed before keeps
     * the day it was given.
     */
    public function testThePlatformMayAddYearsToTheRetention(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext(), 'company.retention_extra_years', SettingLevel::Platform, 5, null);
        $this->closeDown();

        $year = (int) substr(self::dayOf($this->company), 0, 4);
        self::assertSame(($year + 15).'-12-31', $this->stringAt($this->json(), 'retainUntil'), "ten years of Tunisia's, five of the platform's");
    }

    #[DataProvider('proofOrNone')]
    public function testACompanyWorkingHasNothingToReopen(bool $proved): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        if ($proved) {
            $this->stepUp(self::PASSWORD);
        }

        $this->postJson($this->path().'/reopen', []);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('not_closed_down', $this->stringAt($this->json(), 'error'));
        self::assertSame(Company::STATUS_ACTIVE, $this->companyStatus());
    }

    public function testOnlyTheOwnerReopensIt(): void
    {
        $this->createUser('manager@twes.local', self::PASSWORD, $this->company, ['*'], 'manager');
        $this->closeDown();
        $this->login('manager@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->postJson($this->path().'/reopen', []);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(Company::STATUS_CLOSED, $this->companyStatus());
    }

    public function testAnOperatorApprovingOrRejectingItNeverReopensIt(): void
    {
        $this->closeDown();
        $this->createUser('op@twes.local', self::PASSWORD, operator: true);
        $this->login('op@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        self::assertResponseIsSuccessful();

        foreach (['approve', 'reject'] as $decision) {
            $this->postJson('/api/platform/companies/'.$this->company->getId()->toRfc4122().'/'.$decision, []);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, $decision);
            // The operator's screen says why, not another refusal's words.
            self::assertSame([['propertyPath' => '', 'reason' => 'company_closed_down', 'params' => []]], $this->refusals(), $decision);
            self::assertSame(Company::STATUS_CLOSED, $this->companyStatus(), $decision);
        }
    }

    private function closeDown(): void
    {
        $this->login('owner@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path().'/close-down', []);
        self::assertResponseIsSuccessful();
    }

    /** @return array<mixed> */
    private function sessionCompany(): array
    {
        $company = $this->json()['company'] ?? null;
        if (!\is_array($company)) {
            self::fail('the session names no company');
        }

        return $company;
    }

    /** @return list<string> */
    private function sessionPermissions(): array
    {
        $permissions = $this->json()['permissions'] ?? null;
        self::assertIsArray($permissions);

        return array_values(array_filter($permissions, \is_string(...)));
    }

    /** As if it had closed that long ago: what it was given then moves back with it. */
    private function closedDaysAgo(int $days): void
    {
        $closedAt = self::heldNow()->modify("-$days days")->format('Y-m-d H:i:s');
        $this->em()->getConnection()->executeStatement('UPDATE company SET reopen_until = reopen_until - (closed_down_at - ?::timestamp), closed_down_at = ? WHERE id = ?', [$closedAt, $closedAt, $this->company->getId()->toRfc4122()]);
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function companyStatus(): string
    {
        $status = $this->em()->getConnection()->fetchOne('SELECT status FROM company WHERE id = ?', [$this->company->getId()->toRfc4122()]);
        self::assertIsString($status);

        return $status;
    }

    private function role(string $name): Role
    {
        return $this->em()->getRepository(Role::class)->findOneBy(['company' => $this->company, 'name' => $name]) ?? throw new \LogicException("no $name role");
    }

    private function journalCount(string $action): int
    {
        return $this->numberOf('SELECT COUNT(*) FROM audit_log WHERE action = ? AND entity_id = ?', $action);
    }

    private function numberOf(string $sql, ?string $action = null): int
    {
        $parameters = null === $action ? [$this->company->getId()->toRfc4122()] : [$action, $this->company->getId()->toRfc4122()];
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsInt($count);

        return $count;
    }
}
