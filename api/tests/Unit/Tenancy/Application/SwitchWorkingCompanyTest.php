<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\LiveChange;
use App\Tenancy\Application\Member\NotAMember;
use App\Tenancy\Application\Session\SwitchWorkingCompany;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\Permission;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryCurrentCompany;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\RecordingLiveChanges;
use App\Tests\Support\SupportDoubles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(SwitchWorkingCompany::class)]
final class SwitchWorkingCompanyTest extends TestCase
{
    private InMemoryMemberships $memberships;
    private InMemoryCurrentCompany $currentCompany;
    private SwitchWorkingCompany $switch;
    private User $user;
    private RecordingLiveChanges $said;

    protected function setUp(): void
    {
        $this->memberships = new InMemoryMemberships();
        $this->currentCompany = new InMemoryCurrentCompany();
        $transactions = new FakeTransactions();
        $this->said = new RecordingLiveChanges($transactions);
        $this->switch = new SwitchWorkingCompany($this->memberships, $this->currentCompany, new MockClock('2026-09-25 09:00:00'), SupportDoubles::access($this->memberships), SupportDoubles::visits(), $transactions, new SessionChanges($this->said));
        $this->user = new User(Email::fromString('user@twes.local'), 'Someone', 'fr', new \DateTimeImmutable());
    }

    public function testWorkingCompanyBecomesTheOneChosen(): void
    {
        $company = $this->join('Acme');

        $this->switch->to($this->user->getId(), $company->getId());

        self::assertNotNull($this->currentCompany->id());
        self::assertTrue($company->getId()->equals($this->currentCompany->id()));
    }

    public function testACompanyTheUserIsNotAMemberOfIsRefused(): void
    {
        $this->expectException(NotAMember::class);
        $this->switch->to($this->user->getId(), Uuid::v7());
    }

    public function testARefusedSwitchLeavesTheSessionCompanyAlone(): void
    {
        $mine = $this->join('Mine');
        $this->switch->to($this->user->getId(), $mine->getId());

        try {
            $this->switch->to($this->user->getId(), Uuid::v7());
        } catch (NotAMember) {
        }

        self::assertNotNull($this->currentCompany->id());
        self::assertTrue($mine->getId()->equals($this->currentCompany->id()));
    }

    public function testAnotherUsersMembershipDoesNotOpenTheCompany(): void
    {
        $theirs = new Company('Theirs', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $other = new User(Email::fromString('other@twes.local'), 'Other', 'fr', new \DateTimeImmutable());
        $this->memberships->save(new Membership($other, $theirs, new Role(Role::OWNER, [Permission::WILDCARD], null, new \DateTimeImmutable()), new \DateTimeImmutable()));

        $this->expectException(NotAMember::class);
        $this->switch->to($this->user->getId(), $theirs->getId());
    }

    /** Every tab of the person shares the session: one still drawn for the company left would write into the other. */
    public function testThePersonsOtherTabsHearTheCompanyMovedAndNothingWhenItDidNot(): void
    {
        $acme = $this->join('Acme');
        $this->switch->leave($this->user->getId());
        self::assertSame([], $this->heard(), 'no company before, none after');

        $this->switch->to($this->user->getId(), $acme->getId());
        $this->switch->to($this->user->getId(), $acme->getId());
        $this->switch->leave($this->user->getId());

        $heard = ['session', SessionChanges::COMPANY, null, $this->user->getId()->toRfc4122()];
        self::assertSame([$heard, $heard], $this->heard());
    }

    /** @return list<array{string, string, ?string, ?string}> */
    private function heard(): array
    {
        return \array_map(static fn (LiveChange $change): array => [$change->kind, $change->action, $change->companyId?->toRfc4122(), $change->forUserId?->toRfc4122()], $this->said->staged);
    }

    private function join(string $name): Company
    {
        $company = new Company($name, 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->memberships->save(new Membership($this->user, $company, new Role(Role::OWNER, [Permission::WILDCARD], null, new \DateTimeImmutable()), new \DateTimeImmutable()));

        return $company;
    }
}
