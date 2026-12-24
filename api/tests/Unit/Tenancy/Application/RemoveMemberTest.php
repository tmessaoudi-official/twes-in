<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Tenancy\Application\Member\AdminGrantsSettings;
use App\Tenancy\Application\Member\LastOwner;
use App\Tenancy\Application\Member\MembershipChanges;
use App\Tenancy\Application\Member\NotAMember;
use App\Tenancy\Application\Member\OwnMembership;
use App\Tenancy\Application\Member\RemoveMember;
use App\Tenancy\Application\Member\RoleBounds;
use App\Tenancy\Application\Member\RoleNotManageable;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\Permission;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryNotifications;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(RemoveMember::class)]
final class RemoveMemberTest extends TestCase
{
    private InMemoryMemberships $memberships;
    private InMemoryAuditTrail $audit;
    private RemoveMember $remove;
    private Company $company;
    private Role $owner;
    private Role $member;
    private Role $admin;

    protected function setUp(): void
    {
        $this->memberships = new InMemoryMemberships();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->remove = new RemoveMember($this->memberships, new RoleBounds($this->memberships, new InMemoryCompanies(), new ReadSetting(new ResolveSettings(new SettingCatalog([new AdminGrantsSettings()]), new InMemorySettings()))), $this->audit, new MockClock('2026-09-09 10:00:00'), $transactions, new InMemoryNotifications(), new MembershipChanges(new RecordingLiveChanges($transactions)));
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->owner = new Role(Role::OWNER, [Permission::WILDCARD], null, new \DateTimeImmutable());
        $this->member = new Role(Role::MEMBER, ['company.read'], null, new \DateTimeImmutable());
        $this->admin = new Role(Role::ADMIN, ['user.read', 'user.write'], null, new \DateTimeImmutable());
    }

    public function testAMemberIsRemoved(): void
    {
        $this->join('owner@twes.local', $this->owner);
        $leaving = $this->join('member@twes.local', $this->member);

        $this->remove->handle($this->company->getId(), $leaving->getUser()->getId(), null);

        self::assertNull($this->memberships->ofUserInCompany($leaving->getUser()->getId(), $this->company->getId()));
    }

    public function testSomeoneWhoIsNotAMemberCannotBeRemoved(): void
    {
        $this->expectException(NotAMember::class);
        $this->remove->handle($this->company->getId(), Uuid::v7(), null);
    }

    public function testTheOnlyOwnerCannotBeRemoved(): void
    {
        $only = $this->join('owner@twes.local', $this->owner);
        $this->join('member@twes.local', $this->member);

        $this->expectException(LastOwner::class);
        $this->remove->handle($this->company->getId(), $only->getUser()->getId(), null);
    }

    public function testTheRefusedOwnerIsStillAMember(): void
    {
        $only = $this->join('owner@twes.local', $this->owner);

        try {
            $this->remove->handle($this->company->getId(), $only->getUser()->getId(), null);
        } catch (LastOwner) {
        }

        self::assertNotNull($this->memberships->ofUserInCompany($only->getUser()->getId(), $this->company->getId()));
    }

    public function testNobodyRemovesThemselvesNotEvenOneOfTwoOwners(): void
    {
        $first = $this->join('one@twes.local', $this->owner);
        $this->join('two@twes.local', $this->owner);
        $self = $first->getUser()->getId();

        try {
            $this->remove->handle($this->company->getId(), $self, $self);
            self::fail('removing oneself was not refused');
        } catch (OwnMembership) {
        }

        self::assertNotNull($this->memberships->ofUserInCompany($self, $this->company->getId()));
        self::assertSame([], $this->audit->entries);
    }

    public function testOneOfTwoOwnersCanBeRemoved(): void
    {
        $first = $this->join('one@twes.local', $this->owner);
        $this->join('two@twes.local', $this->owner);

        $this->remove->handle($this->company->getId(), $first->getUser()->getId(), null);

        self::assertNull($this->memberships->ofUserInCompany($first->getUser()->getId(), $this->company->getId()));
    }

    public function testRemovalIsAudited(): void
    {
        $actor = $this->join('owner@twes.local', $this->owner)->getUser()->getId();
        $leaving = $this->join('member@twes.local', $this->member);

        $this->remove->handle($this->company->getId(), $leaving->getUser()->getId(), $actor);

        self::assertCount(1, $this->audit->entries);
        self::assertSame('membership.removed', $this->audit->entries[0]->action);
        self::assertSame($actor, $this->audit->entries[0]->actorUserId);
    }

    public function testAnAdminRemovesMembersButNeverAnAdminOrAnOwner(): void
    {
        $owner = $this->join('owner@twes.local', $this->owner);
        // A second owner, so removing the first is refused for the admin's role and never as the last owner.
        $this->join('second-owner@twes.local', $this->owner);
        $actor = $this->join('admin@twes.local', $this->admin);
        $otherAdmin = $this->join('other-admin@twes.local', $this->admin);
        $member = $this->join('member@twes.local', $this->member);

        foreach (['an owner' => $owner, 'another admin' => $otherAdmin] as $case => $target) {
            try {
                $this->remove->handle($this->company->getId(), $target->getUser()->getId(), $actor->getUser()->getId());
                self::fail("an admin removed $case");
            } catch (RoleNotManageable) {
            }
            self::assertNotNull($this->memberships->ofUserInCompany($target->getUser()->getId(), $this->company->getId()), $case);
        }
        $this->remove->handle($this->company->getId(), $member->getUser()->getId(), $actor->getUser()->getId());

        self::assertNull($this->memberships->ofUserInCompany($member->getUser()->getId(), $this->company->getId()));
        self::assertCount(1, $this->audit->entries, 'a refusal is not a removal');
    }

    public function testAnOwnerRemovesAnAdminAndAnotherOwner(): void
    {
        $actor = $this->join('owner@twes.local', $this->owner);
        $otherOwner = $this->join('other-owner@twes.local', $this->owner);
        $admin = $this->join('admin@twes.local', $this->admin);

        $this->remove->handle($this->company->getId(), $admin->getUser()->getId(), $actor->getUser()->getId());
        $this->remove->handle($this->company->getId(), $otherOwner->getUser()->getId(), $actor->getUser()->getId());

        self::assertSame([null, null], [$this->memberships->ofUserInCompany($admin->getUser()->getId(), $this->company->getId()), $this->memberships->ofUserInCompany($otherOwner->getUser()->getId(), $this->company->getId())]);
    }

    /** Somebody taken off the company while their own act waited its turn is a stranger to it, never the platform. */
    public function testAnAccountThatIsNoMemberOfTheCompanyRemovesNobody(): void
    {
        $this->join('owner@twes.local', $this->owner);
        foreach ([$this->join('second-owner@twes.local', $this->owner), $this->join('member@twes.local', $this->member)] as $target) {
            try {
                $this->remove->handle($this->company->getId(), $target->getUser()->getId(), Uuid::v7());
                self::fail('a stranger removed '.$target->getUser()->getEmail());
            } catch (RoleNotManageable) {
            }
        }

        self::assertSame([], $this->audit->entries);
    }

    public function testAPlainMemberRemovesNobody(): void
    {
        $this->join('owner@twes.local', $this->owner);
        $actor = $this->join('member@twes.local', $this->member);
        $other = $this->join('other@twes.local', $this->member);

        $this->expectException(RoleNotManageable::class);
        $this->remove->handle($this->company->getId(), $other->getUser()->getId(), $actor->getUser()->getId());
    }

    private function join(string $email, Role $role): Membership
    {
        $membership = new Membership(new User(Email::fromString($email), 'Someone', 'fr', new \DateTimeImmutable()), $this->company, $role, new \DateTimeImmutable());
        $this->memberships->save($membership);

        return $membership;
    }
}
