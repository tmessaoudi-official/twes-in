<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\Domain\Model\AuditLog;
use App\Files\Domain\Model\StoredFile;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Inbox\Domain\Model\InboxItem;
use App\Licensing\Application\ManageSubscriptions;
use App\Licensing\Application\TellLapsingSubscriptions;
use App\Licensing\Domain\ValueObject\BillingPeriod;
use App\Licensing\Domain\ValueObject\PeriodUnit;
use App\Licensing\Domain\ValueObject\SubscriptionTerms;
use App\ModuleRegistry\Application\ModuleInterests;
use App\ModuleRegistry\Domain\Model\ModuleInterest;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Closing\TellClosedCompaniesNearRemoval;
use App\Tenancy\Application\Invitation\TellRunOutInvitations;
use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Application\Support\TellGrantsEndedByTheInstallation;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use App\Tests\Support\RefusedFlush;

/**
 * A pass telling each company, or each sender, what drew near or ended takes each on its own: one that cannot be told
 * waits for the next pass and keeps none of the others waiting. One the start runs still fails, once the others are told.
 */
final class TellPassIsolationTest extends ApiTestCase
{
    public function testSubscriptionsAboutToEnd(): void
    {
        $operator = $this->createUser('op@twes.local', 'password-1234', operator: true);
        foreach ($this->threeCompanies() as $company) {
            $terms = new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Month), null, self::heldNow()->modify('+3 days'), null, null, 7);
            static::getContainer()->get(ManageSubscriptions::class)->set($company->getId(), $terms, $operator->getId(), 0);
        }

        $this->tellsAllButTheFirst(TellLapsingSubscriptions::LAPSING, static fn (): int => static::getContainer()->get(TellLapsingSubscriptions::class)->handle());
    }

    public function testInvitationsRunOut(): void
    {
        foreach ($this->threeCompanies() as $i => $company) {
            $role = $this->em()->getRepository(Role::class)->findOneBy(['company' => $company, 'name' => Role::OWNER]) ?? self::fail('no role');
            $this->em()->persist(new Invitation($company, Email::fromString('late'.$i.'@twes.local'), $role, InvitationToken::generate(), self::heldNow()->modify('-9 days'), new \DateInterval('P7D'), $this->ownerOf($company)));
        }
        $this->em()->flush();

        $this->tellsAllButTheFirst(TellRunOutInvitations::EXPIRED, static fn (): int => static::getContainer()->get(TellRunOutInvitations::class)->handle());
    }

    /** More that cannot be told than one run tells stay at the head of the list, and the run reads on past them. */
    public function testAFullRunOfInvitationsThatCannotBeToldKeepsNoLaterOneWaiting(): void
    {
        [$company] = $this->threeCompanies();
        $role = $this->em()->getRepository(Role::class)->findOneBy(['company' => $company, 'name' => Role::OWNER]) ?? self::fail('no role');
        foreach (range(0, 200) as $i) {
            $this->em()->persist(new Invitation($company, Email::fromString('late'.$i.'@twes.local'), $role, InvitationToken::generate(), self::heldNow()->modify('-20 days')->modify("+$i minutes"), new \DateInterval('P7D'), $this->ownerOf($company)));
        }
        $this->em()->flush();
        $this->em()->clear();
        $refused = new RefusedFlush(static fn (AuditLog|StoredFile|InboxItem $written): bool => $written instanceof InboxItem && 'late200@twes.local' !== ($written->getPayload()['email'] ?? null));

        self::assertSame(1, $refused->during($this->em(), static fn (): int => static::getContainer()->get(TellRunOutInvitations::class)->handle()));
        self::assertSame(1, $this->told(TellRunOutInvitations::EXPIRED), 'the latest, behind two hundred refused');
    }

    public function testClosedCompaniesSoonRemoved(): void
    {
        foreach ($this->threeCompanies() as $company) {
            $company->closeDown(self::heldNow()->modify('-10 years'), self::heldNow()->modify('+10 days'), self::heldNow()->modify('-9 years'));
        }
        $this->em()->flush();

        $this->tellsAllButTheFirst(TellClosedCompaniesNearRemoval::REMOVAL_NEAR, static fn (): int => static::getContainer()->get(TellClosedCompaniesNearRemoval::class)->handle());
    }

    public function testSupportGrantsTheInstallationEnded(): void
    {
        foreach ($this->threeCompanies() as $company) {
            $this->em()->persist(new SupportGrant($company, $this->ownerOf($company), 24, self::heldNow()));
        }
        $this->em()->flush();
        $statement = file_get_contents(\dirname(__DIR__, 3).'/scripts/onprem/lib/end-named-grants.sql');
        self::assertIsString($statement);
        $this->em()->getConnection()->executeStatement('UPDATE support_grant SET operator_named = TRUE');
        self::assertEquals(3, $this->em()->getConnection()->fetchOne($statement));

        $this->tellsAllButTheFirst(ManageSupportAccess::ENDED, static fn (): int => static::getContainer()->get(TellGrantsEndedByTheInstallation::class)->tell(), atTheStart: true);
    }

    public function testModulesArrived(): void
    {
        foreach ($this->threeCompanies() as $company) {
            $this->em()->persist(new ModuleInterest($company, 'quotes', self::heldNow()));
        }
        $this->em()->flush();

        $this->tellsAllButTheFirst(ModuleInterests::ARRIVED, static fn (): int => static::getContainer()->get(ModuleInterests::class)->announceArrivals(), atTheStart: true);
    }

    /** @param callable(): int $pass how many it told */
    private function tellsAllButTheFirst(string $notice, callable $pass, bool $atTheStart = false): void
    {
        $this->em()->clear();
        $told = null;
        try {
            $told = RefusedFlush::ofTheFirstNotice($notice)->during($this->em(), $pass);
        } catch (\RuntimeException $failure) {
            self::assertSame(RefusedFlush::SAID, $failure->getMessage());
        }

        self::assertSame($atTheStart ? null : 2, $told, 'a start says it failed, a scheduled pass how many it told');
        self::assertSame(2, $this->told($notice), 'the two after the one refused');
        self::assertSame(1, $pass(), 'the one refused waits for the next pass alone');
        self::assertSame(3, $this->told($notice));
        self::assertSame(0, $pass());
    }

    private function told(string $notice): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM inbox_item WHERE type = ?', [$notice]));
    }

    /** @return list<Company> */
    private function threeCompanies(): array
    {
        return \array_map(function (string $name): Company {
            $this->createUser(strtolower($name).'@twes.local', 'password-1234', $company = $this->createCompany($name), ['*'], Role::OWNER);

            return $company;
        }, ['Un', 'Deux', 'Trois']);
    }

    private function ownerOf(Company $company): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['email' => strtolower($company->getName()).'@twes.local']) ?? self::fail('no owner');
    }
}
