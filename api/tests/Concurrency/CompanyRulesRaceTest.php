<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\ModuleRegistry\Application\ManageModules;
use App\ModuleRegistry\Application\ModuleCatalog;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\ActWhileTakenOffTheCompany;
use App\Tests\Concurrency\Support\Steps\InviteAtARoleBeingDeleted;
use App\Tests\Concurrency\Support\Steps\LeaveACompanyOwnerless;
use App\Tests\Concurrency\Support\Steps\LowerOrRemoveAnOwner;
use App\Tests\Concurrency\Support\Steps\OpenACompany;
use App\Tests\Concurrency\Support\Steps\OpenToSupport;
use App\Tests\Concurrency\Support\Steps\SwitchAModule;
use App\Tests\Functional\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What holds of a company as a whole while two changes to different rows are decided at once: it keeps an owner, a module
 * that is on has what it needs, and one window at most is open to support. Each change holds what it decides on
 * (`MembershipRepository::lockedOfCompany`, `CompaniesOwnedAlone::hold`, `ModuleStateRepository::lockedOfCompany`,
 * `CompanyRepository::lockedOfId`) and reads it again: without it each case is red.
 */
final class CompanyRulesRaceTest extends ApiTestCase
{
    private Company $company;
    private Membership $ali;
    private Membership $sonia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Race '.bin2hex(random_bytes(6)));
        $owner = new Role(Role::OWNER, ['*'], $this->company, self::heldNow());
        $this->em()->persist($owner);
        $this->em()->persist(new Role(Role::ADMIN, ['user.read', 'user.write'], $this->company, self::heldNow()));
        $this->ali = $this->owner('ali', $owner);
        $this->sonia = $this->owner('sonia', $owner);
        $this->em()->flush();
    }

    /** @return iterable<string, array{bool, bool}> whether each acts on the other, and whether by removing them */
    public static function waysToLeaveNoOwner(): iterable
    {
        yield 'each steps down' => [false, false];
        yield 'each lowers the other' => [true, false];
        yield 'each removes the other' => [true, true];
    }

    #[DataProvider('waysToLeaveNoOwner')]
    public function testTheTwoOwnersActingAtOnceLeaveOne(bool $onEachOther, bool $remove): void
    {
        $owners = [$this->ali->getUser()->getId()->toRfc4122(), $this->sonia->getUser()->getId()->toRfc4122()];

        $outcomes = Race::run(LowerOrRemoveAnOwner::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'actors' => $owners,
            'targets' => $onEachOther ? array_reverse($owners) : $owners,
            'remove' => $remove,
        ]);

        self::assertOneDone($outcomes);
        self::assertSame(1, $this->owners());
    }

    /** @return iterable<string, array{bool}> */
    public static function actsOfAnAdministrator(): iterable
    {
        yield 'removing a member' => [false];
        yield 'inviting somebody' => [true];
    }

    /** Whoever acts is judged by what they are once the members are held, not by what the company's door read. */
    #[DataProvider('actsOfAnAdministrator')]
    public function testAnAdministratorTakenOffTheCompanyMeanwhileChangesNobody(bool $invite): void
    {
        $company = $this->company->getId();
        $roles = $this->em()->getRepository(Role::class);
        $admin = $this->owner('admin', $roles->findOneBy(['company' => $this->company, 'name' => Role::ADMIN]) ?? throw new \LogicException('no admin role'));
        $member = new Role(Role::MEMBER, ['user.read'], $this->company, self::heldNow());
        $this->em()->persist($member);
        $target = $this->owner('member', $member);
        $this->em()->flush();

        $outcomes = Race::run(ActWhileTakenOffTheCompany::class, 2, [
            'company' => $company->toRfc4122(),
            'owner' => $this->ali->getUser()->getId()->toRfc4122(),
            'admin' => $admin->getUser()->getId()->toRfc4122(),
            'target' => $target->getUser()->getId()->toRfc4122(),
            'invite' => $invite,
        ]);

        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), self::said($outcomes));
        self::assertStringContainsString('Your role in this company does not', $outcomes[1]->message, self::said($outcomes));
        $connection = $this->em()->getConnection();
        self::assertSame(3, Rows::int($connection->fetchOne('SELECT count(*) FROM membership WHERE company_id = ?', [$company->toRfc4122()])), 'the administrator alone is gone');
        self::assertSame(0, Rows::int($connection->fetchOne('SELECT count(*) FROM invitation WHERE company_id = ?', [$company->toRfc4122()])));
    }

    public function testTheTwoOwnersOpeningToSupportAtOnceLeaveOneWindowOpen(): void
    {
        $outcomes = Race::run(OpenToSupport::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'owners' => [$this->ali->getUser()->getId()->toRfc4122(), $this->sonia->getUser()->getId()->toRfc4122()],
        ]);

        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), self::said($outcomes));
        $connection = $this->em()->getConnection();
        self::assertSame(2, Rows::int($connection->fetchOne('SELECT count(*) FROM support_grant WHERE company_id = ?', [$this->company->getId()->toRfc4122()])));
        self::assertSame(1, Rows::int($connection->fetchOne('SELECT count(*) FROM support_grant WHERE company_id = ? AND ended_at IS NULL', [$this->company->getId()->toRfc4122()])), 'the second ended the first');
    }

    public function testAnOwnerStepsDownWhileTheOtherOnesAccountIsDeleted(): void
    {
        $this->sonia->getUser()->requestDeletion(self::heldNow()->modify('-400 days'), self::heldNow()->modify('-393 days'));
        $this->em()->flush();

        $outcomes = Race::run(LeaveACompanyOwnerless::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'staying' => $this->ali->getUser()->getId()->toRfc4122()]);

        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), self::said($outcomes));
        self::assertSame(1, $this->owners(), 'the account of a company\'s only owner is kept: '.self::said($outcomes));
    }

    public function testAModuleSwitchedOnWhileTheOneItNeedsIsSwitchedOffNeverStandsAlone(): void
    {
        $modules = static::getContainer()->get(ManageModules::class);
        foreach (array_reverse($this->neededBefore('customers')) as $dependent) {
            $modules->switch($this->company, $dependent, false, null);
        }

        $outcomes = Race::run(SwitchAModule::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'keys' => ['invoices', 'customers'], 'on' => ['1', '0']]);

        self::assertOneDone($outcomes);
        $this->em()->clear();
        $on = static::getContainer()->get(ModuleStates::class)->enabledKeys($this->company->getId());
        self::assertSame(\in_array('invoices', $on, true), \in_array('customers', $on, true), implode(', ', $on));
    }

    /** The invitation would be left at no role, its link refused, with nobody told. */
    public function testARoleSomebodyIsBeingInvitedAtIsNotDeleted(): void
    {
        $role = new Role('Comptoir', ['user.read'], $this->company, self::heldNow());
        $this->em()->persist($role);
        $this->em()->flush();
        $email = 'counter-'.bin2hex(random_bytes(6)).'@twes.local';

        $outcomes = Race::run(InviteAtARoleBeingDeleted::class, 2, [
            'company' => $this->company->getId()->toRfc4122(), 'owner' => $this->ali->getUser()->getId()->toRfc4122(),
            'role' => $role->getId()->toRfc4122(), 'named' => 'Comptoir', 'email' => $email, 'signal' => Signal::draw(),
        ]);

        self::assertOneDone($outcomes);
        self::assertStringContainsString($email, $outcomes[1]->message, self::said($outcomes));
        self::assertSame($role->getId()->toRfc4122(), $this->em()->getConnection()->fetchOne('SELECT role_id FROM invitation WHERE email = ?', [$email]));
    }

    public function testTwoCompaniesOfOneNameOpenedAtOnceLeaveOne(): void
    {
        $name = 'Jumelle '.bin2hex(random_bytes(6));

        $outcomes = Race::run(OpenACompany::class, 2, ['name' => $name, 'signal' => Signal::draw()]);

        self::assertOneDone($outcomes);
        self::assertSame(1, Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM company WHERE name = ?', [$name])));
    }

    /**
     * The modules standing on this one, each after the one it stands on: switched off from the last to the first.
     *
     * @return list<string>
     */
    private function neededBefore(string $key): array
    {
        $found = [];
        $catalog = static::getContainer()->get(ModuleCatalog::class);
        $enabled = static::getContainer()->get(ModuleStates::class)->enabledKeys($this->company->getId());
        $visit = static function (string $needed) use (&$visit, &$found, $catalog, $enabled): void {
            foreach ($catalog->dependentsOf($needed) as $dependent) {
                if (\in_array($dependent, $enabled, true)) {
                    $found = array_values(array_diff($found, [$dependent]));
                    $found[] = $dependent;
                    $visit($dependent);
                }
            }
        };
        $visit($key);

        return $found;
    }

    private function owner(string $name, Role $role): Membership
    {
        $user = $this->createUser($name.'-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234');
        $membership = new Membership($user, $this->company, $role, self::heldNow());
        $this->em()->persist($membership);

        return $membership;
    }

    private function owners(): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne(
            'SELECT count(*) FROM membership m JOIN role r ON r.id = m.role_id WHERE m.company_id = ? AND r.name = ?',
            [$this->company->getId()->toRfc4122(), Role::OWNER],
        ));
    }

    /** @param list<Outcome> $outcomes */
    private static function assertOneDone(array $outcomes): void
    {
        $kinds = \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes);
        sort($kinds);
        self::assertSame([Outcome::ERROR, Outcome::OK], $kinds, self::said($outcomes));
    }

    /** @param list<Outcome> $outcomes */
    private static function said(array $outcomes): string
    {
        return implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
    }
}
