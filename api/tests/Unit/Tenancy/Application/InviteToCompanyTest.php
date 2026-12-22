<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Application\Invitation\InvitationSettings;
use App\Tenancy\Application\Invitation\InviteRequest;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Invitation\MailInvitation;
use App\Tenancy\Application\Member\AdminGrantsSettings;
use App\Tenancy\Application\Member\AlreadyAMember;
use App\Tenancy\Application\Member\RoleBounds;
use App\Tenancy\Application\Member\RoleNotManageable;
use App\Tenancy\Application\Member\UnknownRole;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\Permission;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryInvitationMailer;
use App\Tests\Support\InMemoryInvitationMailQueue;
use App\Tests\Support\InMemoryInvitations;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryNotifications;
use App\Tests\Support\InMemoryRoles;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(InviteToCompany::class)]
final class InviteToCompanyTest extends TestCase
{
    private InMemoryCompanies $companies;
    private InMemoryUsers $users;
    private InMemoryMemberships $memberships;
    private InMemoryInvitations $invitations;
    private InMemoryInvitationMailer $mailer;
    private InMemoryInvitationMailQueue $queue;
    private InMemoryNotifications $notifications;
    private InMemoryAuditTrail $audit;
    private InviteToCompany $invite;
    private InMemoryRoles $roles;
    private Company $company;
    private InMemorySettings $settings;

    protected function setUp(): void
    {
        $this->companies = new InMemoryCompanies();
        $this->users = new InMemoryUsers();
        $this->memberships = new InMemoryMemberships();
        $this->invitations = new InMemoryInvitations();
        $this->mailer = new InMemoryInvitationMailer();
        $this->notifications = new InMemoryNotifications();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $roles = new InMemoryRoles();
        $roles->save(new Role(Role::OWNER, [Permission::WILDCARD], null, new \DateTimeImmutable()));
        $roles->save(new Role(Role::MEMBER, ['company.read'], null, new \DateTimeImmutable()));
        $roles->save(new Role(Role::ADMIN, ['user.read', 'user.write'], null, new \DateTimeImmutable()));
        $this->roles = $roles;
        $this->settings = new InMemorySettings();
        $clock = new MockClock('2026-09-09 10:00:00');
        // The worker's part runs as soon as an invitation is queued: what these cases read is the mail it sends.
        $this->queue = new InMemoryInvitationMailQueue();
        $this->queue->worker = new MailInvitation($this->invitations, $this->mailer, $clock, $transactions, new ReadSetting(new ResolveSettings(new SettingCatalog([new PresentationSettings(ShippedLanguages::catalogue())]), new InMemorySettings())), 'https://twes.test/invitations/{token}');

        $this->invite = new InviteToCompany(
            $this->companies,
            $this->users,
            $roles,
            new RoleBounds($this->memberships, $this->companies, new ReadSetting(new ResolveSettings(new SettingCatalog([new AdminGrantsSettings()]), new InMemorySettings()))),
            $this->invitations,
            $this->memberships,
            $this->queue,
            $this->notifications,
            $this->audit,
            $clock,
            new ReadSetting(new ResolveSettings(new SettingCatalog([new InvitationSettings()]), $this->settings)),
            $transactions,
        );

        $this->company = Company::pending('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->companies->save($this->company);
    }

    public function testTheInvitationIsQueuedAndNotMailedByTheRequest(): void
    {
        $this->queue->worker = null;

        $this->invite->handle(new InviteRequest($this->company->getId(), 'joiner@twes.local', Role::MEMBER), null);

        self::assertCount(1, $this->invitations->invitations);
        self::assertEquals([$this->invitations->invitations[0]->getId()], $this->queue->queued);
        self::assertSame([], $this->mailer->sent, 'the worker mails it');
    }

    /** Somebody taken off the company between the check at its door and this one is bounded as a stranger, never as nobody. */
    public function testAnAccountThatIsNoMemberOfTheCompanyInvitesNobodyToIt(): void
    {
        foreach ([Role::OWNER, Role::MEMBER] as $role) {
            try {
                $this->invite->handle(new InviteRequest($this->company->getId(), 'joiner@twes.local', $role), Uuid::v7());
                self::fail("a stranger gave the role $role");
            } catch (RoleNotManageable) {
            }
        }

        self::assertSame([[], []], [$this->invitations->invitations, $this->queue->queued]);
    }

    public function testThePlatformInvitesAnOwnerItsOperatorNamed(): void
    {
        $operator = Uuid::v7();

        $this->invite->handleForPlatform(new InviteRequest($this->company->getId(), 'joiner@twes.local', Role::OWNER), $operator);

        self::assertCount(1, $this->invitations->invitations);
        self::assertSame($operator, $this->audit->entries[0]->actorUserId);
    }

    public function testAnAddressThatAlreadyHasAnAccountIsInvitedByMailAndJoinsNothingYet(): void
    {
        $user = new User(Email::fromString('joiner@twes.local'), 'Joiner', 'fr', new \DateTimeImmutable());
        $this->users->save($user);

        $this->invite->handle($this->request('joiner@twes.local'), null);

        self::assertCount(1, $this->invitations->invitations);
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('joiner@twes.local', $this->mailer->sent[0]->to);
        self::assertNull($this->memberships->ofUserInCompany($user->getId(), $this->company->getId()));
    }

    public function testAnExistingAccountIsToldOfTheInvitationWithoutTheLink(): void
    {
        $user = new User(Email::fromString('joiner@twes.local'), 'Joiner', 'fr', new \DateTimeImmutable());
        $this->users->save($user);

        $this->invite->handle($this->request('joiner@twes.local'), null);

        self::assertCount(1, $this->notifications->published);
        $notification = $this->notifications->published[0];
        self::assertSame('user:'.$user->getId()->toRfc4122(), $notification->channel);
        self::assertSame(InviteToCompany::RECEIVED, $notification->type);
        self::assertSame(['company_id' => $this->company->getId()->toRfc4122(), 'company' => 'Acme', 'role' => Role::MEMBER], $notification->payload);
        // The notification is stored and read by whoever holds the session; the token belongs to the mail alone.
        $raw = substr($this->mailer->sent[0]->acceptUrl, strrpos($this->mailer->sent[0]->acceptUrl, '/') + 1);
        self::assertStringNotContainsString($raw, json_encode($notification->payload, \JSON_THROW_ON_ERROR));
    }

    public function testAnAddressWithNoAccountHasNobodyToNotify(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        self::assertSame([], $this->notifications->published);
    }

    public function testSomeoneAlreadyInTheCompanyIsRefusedBeforeAnythingIsSent(): void
    {
        $this->memberOfTheCompany('joiner@twes.local', Role::MEMBER);

        try {
            $this->invite->handle($this->request('joiner@twes.local'), null);
            self::fail('expected AlreadyAMember');
        } catch (AlreadyAMember) {
        }

        self::assertSame([[], [], []], [$this->mailer->sent, $this->invitations->invitations, $this->notifications->published]);
    }

    public function testAnAddressWithNoAccountIsInvitedByMail(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        self::assertCount(1, $this->invitations->invitations);
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('stranger@twes.local', $this->mailer->sent[0]->to);
        self::assertSame('Acme', $this->mailer->sent[0]->companyName);
    }

    public function testTheMailCarriesTheRawTokenAndTheStoreOnlyItsHash(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        $url = $this->mailer->sent[0]->acceptUrl;
        self::assertMatchesRegularExpression('#^https://twes\.test/invitations/[0-9a-f]{64}$#', $url);
        $raw = substr($url, strrpos($url, '/') + 1);
        self::assertSame(hash('sha256', $raw), $this->invitations->invitations[0]->getTokenHash());
    }

    public function testTheMailCarriesTheCompanysZoneSoTheDeadlineReadsCorrectly(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        // Every timestamp is stored UTC; a deadline a person reads has to be rendered where they are.
        self::assertSame('Africa/Tunis', $this->mailer->sent[0]->timezone);
        self::assertSame('fr', $this->mailer->sent[0]->locale);
    }

    public function testTheInvitationExpires(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        self::assertEquals(
            new \DateTimeImmutable('2026-09-16 10:00:00'),
            $this->invitations->invitations[0]->getExpiresAt(),
        );
    }

    /** An owner inviting someone away for a while gives the link the days the company chose. */
    public function testTheInvitationLivesTheDaysTheCompanyChose(): void
    {
        $this->settings->save(new Setting(SettingAddress::company($this->company), InvitationSettings::VALID_DAYS, 14, new \DateTimeImmutable()));

        $this->invite->handle($this->request('stranger@twes.local'), null);

        self::assertEquals(
            new \DateTimeImmutable('2026-09-23 10:00:00'),
            $this->invitations->invitations[0]->getExpiresAt(),
        );
    }

    public function testInvitingAgainReplacesTheOpenInvitationSoOnlyOneTokenWorks(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);
        $first = $this->invitations->invitations[0]->getTokenHash();

        $this->invite->handle($this->request('stranger@twes.local'), null);

        self::assertCount(1, $this->invitations->invitations);
        self::assertNotSame($first, $this->invitations->invitations[0]->getTokenHash());
    }

    public function testTheAddressIsNormalisedTheWayEmailsAre(): void
    {
        $this->invite->handle($this->request('  STRANGER@Twes.Local '), null);

        self::assertSame('stranger@twes.local', $this->invitations->invitations[0]->getEmail()->value);
    }

    public function testAnUnknownCompanyIsRefusedBeforeAnythingIsSent(): void
    {
        try {
            $this->invite->handle(new InviteRequest(Uuid::v7(), 'stranger@twes.local', Role::MEMBER), null);
            self::fail('expected CompanyNotFound');
        } catch (CompanyNotFound) {
        }

        self::assertSame([], $this->mailer->sent);
        self::assertSame([], $this->invitations->invitations);
    }

    public function testAnInventedRoleIsRefusedBeforeAnythingIsSent(): void
    {
        try {
            $this->invite->handle(new InviteRequest($this->company->getId(), 'stranger@twes.local', 'emperor'), null);
            self::fail('expected UnknownRole');
        } catch (UnknownRole) {
        }

        self::assertSame([], $this->mailer->sent);
        self::assertSame([], $this->invitations->invitations);
    }

    public function testSendingAnInvitationIsAudited(): void
    {
        $actor = $this->memberOfTheCompany('owner@twes.local', Role::OWNER)->getId();

        $this->invite->handle($this->request('stranger@twes.local'), $actor);

        $entry = null;
        foreach ($this->audit->entries as $candidate) {
            if (InviteToCompany::SENT === $candidate->action) {
                $entry = $candidate;
                break;
            }
        }

        self::assertNotNull($entry, 'the invitation was not audited');
        self::assertSame($actor, $entry->actorUserId);
        self::assertArrayNotHasKey('email', $entry->changes, 'the invitation holds the address; the journal names it by its id');
    }

    public function testTheAuditNeverCarriesTheToken(): void
    {
        $this->invite->handle($this->request('stranger@twes.local'), null);

        $raw = substr($this->mailer->sent[0]->acceptUrl, strrpos($this->mailer->sent[0]->acceptUrl, '/') + 1);
        foreach ($this->audit->entries as $entry) {
            self::assertStringNotContainsString($raw, json_encode($entry->changes, \JSON_THROW_ON_ERROR));
        }
    }

    public function testAnAdminInvitesMembersAndAdminsButOnlyAnOwnerInvitesAnOwner(): void
    {
        $admin = $this->memberOfTheCompany('admin@twes.local', Role::ADMIN);
        $owner = $this->memberOfTheCompany('owner@twes.local', Role::OWNER);

        try {
            $this->invite->handle(new InviteRequest($this->company->getId(), 'next-owner@twes.local', Role::OWNER), $admin->getId());
            self::fail('an admin invited an owner');
        } catch (RoleNotManageable) {
        }
        self::assertSame([[], []], [$this->mailer->sent, $this->audit->entries], 'a refused invitation leaves no trace');

        $this->invite->handle(new InviteRequest($this->company->getId(), 'next-admin@twes.local', Role::ADMIN), $admin->getId());
        $this->invite->handle(new InviteRequest($this->company->getId(), 'next-owner@twes.local', Role::OWNER), $owner->getId());

        self::assertCount(2, $this->mailer->sent);
    }

    public function testNobodyInvitesIntoACustomRoleThatHoldsWhatTheyDoNot(): void
    {
        $this->roles->save(new Role('Gestion', ['invoice.issue'], $this->company, new \DateTimeImmutable()));
        $this->roles->save(new Role('Lecture', ['user.read'], $this->company, new \DateTimeImmutable()));
        $admin = $this->memberOfTheCompany('admin@twes.local', Role::ADMIN);
        $owner = $this->memberOfTheCompany('owner@twes.local', Role::OWNER);

        try {
            $this->invite->handle(new InviteRequest($this->company->getId(), 'self@twes.local', 'Gestion'), $admin->getId());
            self::fail('an admin invited into a role holding what they lack');
        } catch (RoleNotManageable) {
        }
        self::assertSame([], $this->mailer->sent, 'a refused invitation sends nothing');

        $this->invite->handle(new InviteRequest($this->company->getId(), 'reader@twes.local', 'Lecture'), $admin->getId());
        $this->invite->handle(new InviteRequest($this->company->getId(), 'manager@twes.local', 'Gestion'), $owner->getId());

        self::assertCount(2, $this->mailer->sent, 'what the admin holds they may give, and an owner may give anything');
    }

    private function memberOfTheCompany(string $email, string $roleName): User
    {
        $user = new User(Email::fromString($email), 'Someone', 'fr', new \DateTimeImmutable());
        $this->users->save($user);
        $role = $this->roles->builtIn($roleName);
        self::assertNotNull($role);
        $this->memberships->save(new Membership($user, $this->company, $role, new \DateTimeImmutable()));

        return $user;
    }

    private function request(string $email): InviteRequest
    {
        return new InviteRequest($this->company->getId(), $email, Role::MEMBER);
    }
}
