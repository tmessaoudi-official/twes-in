<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Tenancy;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\RealtimePublisher;
use App\Tenancy\Application\Invitation\AcceptInvitation;
use App\Tenancy\Application\Invitation\AcceptRequest;
use App\Tenancy\Application\Member\ChangeMemberRole;
use App\Tenancy\Application\Member\RemoveMember;
use App\Tenancy\Application\Role\ManageRoles;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\RoleRepository;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A screen hears the company it works in and the person's own channel, never the person's other companies: a membership
 * gained, lost or given another role is said to the person too, or the company switcher goes on listing the company they
 * were taken out of and never the one they joined.
 */
final class MembershipSaidToThePersonTest extends KernelTestCase
{
    private RecordingRealtimePublisher $publisher;
    private MembershipRepository $memberships;
    private Company $company;
    private User $person;
    private Role $counter;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->publisher = new RecordingRealtimePublisher();
        self::getContainer()->set(RealtimePublisher::class, $this->publisher);
        $this->memberships = self::getContainer()->get(MembershipRepository::class);
        $now = new \DateTimeImmutable();
        $this->company = new Company('Atlas '.bin2hex(random_bytes(6)), 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        self::getContainer()->get(CompanyRepository::class)->save($this->company);
        $this->person = new User(Email::fromString('person-'.bin2hex(random_bytes(6)).'@twes.test'), 'Nadia', 'fr', $now);
        self::getContainer()->get(UserRepository::class)->save($this->person);
        $roles = self::getContainer()->get(RoleRepository::class);
        $this->counter = new Role('comptoir', ['company.read'], $this->company, $now);
        $roles->save($this->counter);
        $roles->save(new Role('atelier', ['company.read'], $this->company, $now));
    }

    public function testThePersonTakenOutHearsIt(): void
    {
        $this->join();

        self::getContainer()->get(RemoveMember::class)->handle($this->company->getId(), $this->person->getId(), null);

        self::assertSame(['membership.removed'], $this->saidToThePerson());
    }

    public function testThePersonGivenAnotherRoleHearsIt(): void
    {
        $this->join();

        self::getContainer()->get(ChangeMemberRole::class)->handle($this->company->getId(), $this->person->getId(), 'atelier', null);

        self::assertSame(['membership.role_changed'], $this->saidToThePerson());
    }

    /** The switcher names each company with the person's role there. */
    public function testThePersonWhoseRoleIsRenamedHearsIt(): void
    {
        $this->join();
        $roles = self::getContainer()->get(ManageRoles::class);

        $roles->revise($this->company, $this->counter->getId(), 'comptoir', ['company.read', 'customer.read'], null, static fn (): bool => true);
        self::assertSame([], $this->saidToThePerson(), 'what a role may do is no part of its name');

        $roles->revise($this->company, $this->counter->getId(), 'caisse', ['company.read', 'customer.read'], null, static fn (): bool => true);
        self::assertSame(['role.revised'], $this->saidToThePerson());
    }

    public function testThePersonJoiningHearsItOnTheirOtherScreens(): void
    {
        $token = InvitationToken::generate();
        self::getContainer()->get(InvitationRepository::class)->save(new Invitation(
            $this->company,
            $this->person->getEmail(),
            $this->counter,
            $token,
            new \DateTimeImmutable(),
            new \DateInterval('P7D'),
            null,
        ));

        self::getContainer()->get(AcceptInvitation::class)->handle(new AcceptRequest($token->raw, null, null));

        self::assertSame(['invitation.accepted'], $this->saidToThePerson());
    }

    private function join(): void
    {
        $this->memberships->save(new Membership($this->person, $this->company, $this->counter, new \DateTimeImmutable()));
    }

    /** @return list<mixed> the actions of the membership changes said on the person's own channel */
    private function saidToThePerson(): array
    {
        $own = 'user:'.$this->person->getId()->toRfc4122();
        $said = [];
        foreach ($this->publisher->pushed as ['channel' => $channel, 'data' => $data]) {
            if ($own === $channel && 'changed' === ($data['type'] ?? null) && 'membership' === ($data['kind'] ?? null)) {
                $said[] = $data['action'] ?? null;
            }
        }

        return $said;
    }
}
