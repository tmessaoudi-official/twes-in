<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Infrastructure;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Licensing\Domain\ValueObject\Access;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Infrastructure\Security\PermissionVoter;
use App\Tests\Support\FixedCompanyAccess;
use App\Tests\Support\InMemoryCompanyProofs;
use App\Tests\Support\InMemoryCurrentCompany;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\SupportDoubles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class PermissionVoterTest extends TestCase
{
    private Company $company;
    private InMemoryMemberships $memberships;
    private InMemoryCurrentCompany $currentCompany;
    private FixedCompanyAccess $access;
    private PermissionVoter $voter;

    protected function setUp(): void
    {
        $this->company = new Company('Demo', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->memberships = new InMemoryMemberships();
        $this->currentCompany = new InMemoryCurrentCompany($this->company->getId());
        $this->access = new FixedCompanyAccess();
        $this->voter = new PermissionVoter($this->memberships, $this->currentCompany, $this->access, SupportDoubles::access($this->memberships), SupportDoubles::entry($this->memberships));
    }

    public function testAMemberWhoseRoleListsThePermissionIsGranted(): void
    {
        $user = $this->member(new Role(Role::MEMBER, ['invoice.read', 'invoice.write'], null, new \DateTimeImmutable()));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($user), null, ['invoice.write']));
    }

    public function testAMemberWhoseRoleDoesNotListThePermissionIsDenied(): void
    {
        $user = $this->member(new Role(Role::MEMBER, ['invoice.read'], null, new \DateTimeImmutable()));

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), null, ['invoice.issue']));
    }

    public function testTheWildcardGrantsEveryCompanyPermission(): void
    {
        $user = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($user), null, ['company.delete']));
    }

    public function testACompanyThatIsNotActiveGrantsItsMembersNothing(): void
    {
        $user = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));

        $this->company->suspend(new \DateTimeImmutable());
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), null, ['invoice.read']));

        $pending = Company::pending('Waiting', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->memberships->save(new Membership($user, $pending, new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()), new \DateTimeImmutable()));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), $pending, ['invoice.read']));
    }

    public function testAClosedCompanyLetsItsMembersReadAndTakeItsBooksWhateverItsSubscription(): void
    {
        $owner = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));
        $this->company->closeDown(new \DateTimeImmutable(), new \DateTimeImmutable('2036-12-31'), new \DateTimeImmutable('2036-01-07'));
        $this->access->access = Access::Locked;

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($owner), null, ['invoice.read']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($owner), null, ['accounting.export']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($owner), null, ['invoice.write']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($owner), null, ['subscription.pay']));
    }

    public function testAnUnpaidSubscriptionNarrowsWhatTheRoleGrantsJudgedOnThePermissionAskedFor(): void
    {
        $owner = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));

        $this->access->access = Access::ReadOnly;
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($owner), null, ['invoice.read']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($owner), null, ['invoice.write']));

        $this->access->access = Access::Locked;
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($owner), null, ['invoice.read']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($owner), null, ['subscription.pay']));
    }

    public function testAUserWithoutAMembershipInTheCurrentCompanyIsDenied(): void
    {
        $user = new User(Email::fromString('x@example.test'), 'X', 'fr', new \DateTimeImmutable());

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), null, ['invoice.read']));
    }

    public function testWithoutACurrentCompanyEveryCompanyPermissionIsDenied(): void
    {
        $user = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));
        $this->currentCompany->set(null);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), null, ['invoice.read']));
    }

    public function testAnExplicitCompanySubjectOverridesTheSessionCompany(): void
    {
        $user = new User(Email::fromString('m@example.test'), 'M', 'fr', new \DateTimeImmutable());
        $other = new Company('Other', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        $this->memberships->save(new Membership($user, $other, new Role(Role::MEMBER, ['invoice.read'], null, new \DateTimeImmutable()), new \DateTimeImmutable()));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($user), $other, ['invoice.read']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($user), null, ['invoice.read']));
    }

    public function testPlatformPermissionsBelongToOperatorsOnlyRegardlessOfMemberships(): void
    {
        $owner = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($owner), null, ['platform.company.create']));

        $operator = new User(Email::fromString('op@example.test'), 'Op', 'fr', new \DateTimeImmutable());
        $operator->setPlatformOperator(true, new \DateTimeImmutable());
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter->vote($this->token($operator), null, ['platform.company.create']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($this->token($operator), null, ['invoice.read']), 'operator scope is outside memberships: no company permission comes with it');
    }

    public function testAnonymousAndNonPermissionAttributes(): void
    {
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote(new NullToken(), null, ['invoice.read']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote(new NullToken(), null, ['ROLE_USER']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote(new NullToken(), null, ['edit']));
    }

    public function testAMemberOfSeveralCompaniesActsInOneOnlyOnceThisSignInProvedItselfForIt(): void
    {
        $proofs = new InMemoryCompanyProofs();
        $voter = new PermissionVoter($this->memberships, $this->currentCompany, $this->access, SupportDoubles::access($this->memberships), SupportDoubles::entry($this->memberships, $proofs));
        $user = $this->member(new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()));
        $this->memberships->save(new Membership($user, new Company('Other', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()), new Role(Role::OWNER, ['*'], null, new \DateTimeImmutable()), new \DateTimeImmutable()));

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token($user), null, ['invoice.read']));

        $proofs->proved($this->company->getId(), new \DateTimeImmutable());
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($this->token($user), null, ['invoice.read']));
    }

    private function member(Role $role): User
    {
        $user = new User(Email::fromString('m@example.test'), 'M', 'fr', new \DateTimeImmutable());
        $this->memberships->save(new Membership($user, $this->company, $role, new \DateTimeImmutable()));

        return $user;
    }

    private function token(User $user): UsernamePasswordToken
    {
        $account = SecurityUser::of($user);

        return new UsernamePasswordToken($account, 'main', $account->getRoles());
    }
}
