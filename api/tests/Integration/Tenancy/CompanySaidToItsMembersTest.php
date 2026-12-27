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
use App\Tenancy\Application\Approval\DecideCompanyApproval;
use App\Tenancy\Application\Closing\RemoveClosedCompanies;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Application\Company\ReviseCompanyProfile;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\RoleRepository;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The company switcher shows each of a person's companies with its status and its logo, and a screen hears the company it
 * works in and the person's own channel alone: what changes there in another of their companies is said to every member,
 * or the switcher goes on offering a company closed since, under the logo it no longer has.
 */
final class CompanySaidToItsMembersTest extends KernelTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private RecordingRealtimePublisher $publisher;
    private Company $company;
    /** @var list<User> */
    private array $members = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->publisher = new RecordingRealtimePublisher();
        self::getContainer()->set(RealtimePublisher::class, $this->publisher);
        $now = new \DateTimeImmutable();
        $this->company = new Company('Atlas '.bin2hex(random_bytes(6)), 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        self::getContainer()->get(CompanyRepository::class)->save($this->company);
        $counter = new Role('comptoir', ['company.read'], $this->company, $now);
        self::getContainer()->get(RoleRepository::class)->save($counter);
        foreach (['Nadia', 'Sami'] as $name) {
            $person = new User(Email::fromString('person-'.bin2hex(random_bytes(6)).'@twes.test'), $name, 'fr', $now);
            self::getContainer()->get(UserRepository::class)->save($person);
            self::getContainer()->get(MembershipRepository::class)->save(new Membership($person, $this->company, $counter, $now));
            $this->members[] = $person;
        }
    }

    public function testAnOperatorsDecisionIsSaidToEveryMember(): void
    {
        $decide = self::getContainer()->get(DecideCompanyApproval::class);
        $operator = $this->members[0]->getId();

        $decide->reject($this->company->getId(), $operator, 'Impayé');
        $decide->approve($this->company->getId(), $operator);

        $this->assertSaidToEveryMember(['company.suspended', 'company.restored']);
    }

    public function testALogoSetTakenOffOrPutBackIsSaidToEveryMember(): void
    {
        $logos = self::getContainer()->get(CompanyLogo::class);
        $contents = (string) base64_decode(self::PNG, true);

        $logo = $logos->set($this->company, 'logo.png', $contents, null);
        $logos->remove($this->company, null);
        $logos->restore($this->company, $logo->getId(), null);

        $this->assertSaidToEveryMember(['company.logo_changed', 'company.logo_removed', 'company.logo_restored']);
    }

    public function testANamePutRightIsSaidToEveryMember(): void
    {
        self::getContainer()->get(ReviseCompanyProfile::class)->handle($this->company, new CompanyProfile(identifiers: ['matricule_fiscal' => '1234567A/A/M/000']), null, name: 'Atlas '.bin2hex(random_bytes(6)));

        $this->assertSaidToEveryMember(['company.profile_revised']);
    }

    public function testACompanyRemovedOnceItsRetentionEndsIsSaidToEveryMember(): void
    {
        $now = new \DateTimeImmutable();
        $this->company->closeDown($now, $now->modify('-1 day'), $now);
        $companies = self::getContainer()->get(CompanyRepository::class);
        $companies->save($this->company);
        $companies->removalTold($this->company, $now, $now->modify('-1 day'));

        self::assertSame(1, self::getContainer()->get(RemoveClosedCompanies::class)->handle());

        $this->assertSaidToEveryMember(['company.removed']);
    }

    /** @param list<string> $actions */
    private function assertSaidToEveryMember(array $actions): void
    {
        foreach ($this->members as $member) {
            self::assertSame($actions, $this->saidOn('user:'.$member->getId()->toRfc4122()), $member->getDisplayName());
        }
        self::assertSame($actions, $this->saidOn('platform'), 'the platform hears each once, however many members');
    }

    /** @return list<mixed> the actions of this company's changes said on that channel */
    private function saidOn(string $wanted): array
    {
        $said = [];
        foreach ($this->publisher->pushed as ['channel' => $channel, 'data' => $data]) {
            if ($wanted === $channel && 'company' === ($data['kind'] ?? null) && $this->company->getId()->toRfc4122() === ($data['id'] ?? null)) {
                $said[] = $data['action'] ?? null;
            }
        }

        return $said;
    }
}
