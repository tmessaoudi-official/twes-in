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
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyActing;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Tenancy\Infrastructure\Worker\ActingForCompany;
use App\Tenancy\Infrastructure\Worker\NoLongerActing;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

/**
 * docs/SPEC.md § 3 Tenancy, for work the worker does for a person (an import, S1.10a): the person judged again when it
 * runs, the rows of every other company out of reach while it runs, and the company filter off again however it ends,
 * since one worker process runs every company's messages one after another.
 */
final class ActingForCompanyTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private TokenStorageInterface $tokens;
    private ActingForCompany $acting;
    private Uuid $mine;
    private Uuid $member;
    private Uuid $reader;
    private Uuid $stranger;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tokens = static::getContainer()->get(TokenStorageInterface::class);
        $this->acting = new ActingForCompany(static::getContainer()->get(CompanyRepository::class), static::getContainer()->get(CompanyActing::class), $this->em, static::getContainer()->get(UserRepository::class), $this->tokens);
        $this->now = new \DateTimeImmutable();

        $mine = new Company('Mine', 'TN', 'TND', 'fr', 'Africa/Tunis', $this->now);
        $theirs = new Company('Theirs', 'TN', 'TND', 'fr', 'Africa/Tunis', $this->now);
        $member = new User(Email::fromString('worker-member@twes.local'), 'Member', 'fr', $this->now);
        $reader = new User(Email::fromString('worker-reader@twes.local'), 'Reader', 'fr', $this->now);
        $stranger = new User(Email::fromString('worker-stranger@twes.local'), 'Stranger', 'fr', $this->now);
        $all = new Role('tester', ['*'], $mine, $this->now);
        $reads = new Role('reads', ['product.read'], $mine, $this->now);
        $theirsToo = new Role('tester', ['*'], $theirs, $this->now);
        foreach ([
            $mine, $theirs, $member, $reader, $stranger, $all, $reads, $theirsToo,
            ProductCategory::create($mine, 'Ours', null, $this->now),
            ProductCategory::create($theirs, 'Theirs only', null, $this->now),
            new Membership($member, $mine, $all, $this->now),
            new Membership($reader, $mine, $reads, $this->now),
            new Membership($stranger, $theirs, $theirsToo, $this->now),
        ] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->em->clear();

        $this->mine = $mine->getId();
        $this->member = $member->getId();
        $this->reader = $reader->getId();
        $this->stranger = $stranger->getId();
    }

    public function testTheWorkReadsItsCompanysRowsAlone(): void
    {
        $seen = $this->acting->run($this->mine, $this->member, 'product.write', function (Company $company): array {
            $this->em->clear();

            return $this->categoryNames();
        });

        self::assertSame(['Ours'], $seen);
    }

    public function testTheFilterIsOffAgainOnceTheWorkIsDone(): void
    {
        $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $company): null => null);
        $this->em->clear();

        self::assertSame(['Ours', 'Theirs only'], $this->categoryNames());
    }

    public function testTheFilterIsOffAgainWhenTheWorkFails(): void
    {
        try {
            $this->acting->run($this->mine, $this->member, 'product.write', static function (Company $company): null {
                // Fails for the company it runs for, as a file that cannot be read does.
                if ('Mine' === $company->getName()) {
                    throw new \RuntimeException('The file could not be read.');
                }

                return null;
            });
            self::fail('The work\'s failure was not passed on.');
        } catch (\RuntimeException $failed) {
            self::assertSame('The file could not be read.', $failed->getMessage());
        }
        $this->em->clear();

        self::assertSame(['Ours', 'Theirs only'], $this->categoryNames());
    }

    public function testWorkForACompanyNeverNestsInsideAnother(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The company filter is already on: work for a company never nests.');

        $this->acting->run($this->mine, $this->member, 'product.write', fn (Company $company): null => $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $inner): null => null));
    }

    /**
     * What the work reaches may ask who is acting, as an import asks whether its person reads costs: it is answered for
     * the job's person, as a request of theirs is, and nobody is signed in on the worker before or after.
     */
    public function testTheWorkIsDoneAsItsPersonAndNobodyIsSignedInAfterwards(): void
    {
        $guard = static::getContainer()->get(CompanyGuard::class);
        $asked = $this->acting->run($this->mine, $this->member, 'product.write', function (Company $company) use ($guard): array {
            $account = $this->tokens->getToken()?->getUser();

            return [$account instanceof SecurityUser ? $account->getId()->toRfc4122() : null, $guard->may($company, 'product.cost.read')];
        });

        self::assertSame([$this->member->toRfc4122(), true], $asked);
        self::assertNull($this->tokens->getToken());
    }

    public function testNobodyIsSignedInAgainWhenTheWorkFails(): void
    {
        try {
            $this->acting->run($this->mine, $this->member, 'product.write', static function (Company $company): null {
                if ('Mine' === $company->getName()) {
                    throw new \RuntimeException('The file could not be read.');
                }

                return null;
            });
            self::fail('The work\'s failure was not passed on.');
        } catch (\RuntimeException $failed) {
            self::assertSame('The file could not be read.', $failed->getMessage());
        }

        self::assertNull($this->tokens->getToken());
    }

    public function testWorkForAPersonNeverRunsWhileSomeoneIsSignedIn(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(SecurityUser::of($this->em->find(User::class, $this->stranger) ?? self::fail('No stranger.')), 'main'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Someone is signed in already: work for a person never runs as anyone else.');

        $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $company): null => null);
    }

    public function testAnAccountDeactivatedSinceIsRefused(): void
    {
        $member = $this->em->find(User::class, $this->member) ?? self::fail('No member.');
        $member->setActive(false, $this->now);
        $this->em->flush();

        $this->expectExceptionObject(new NoLongerActing(NoLongerActing::NOT_A_MEMBER));

        $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $company): null => null);
    }

    /** @return iterable<string, array{string}> */
    public static function whoMayNoLongerDoIt(): iterable
    {
        yield 'a member of another company' => ['stranger'];
        yield 'a member whose role does not grant it' => ['reader'];
    }

    #[DataProvider('whoMayNoLongerDoIt')]
    public function testSomeoneTheCompanyNoLongerLetsDoItIsRefusedBeforeAnythingRuns(string $who): void
    {
        $ran = false;
        try {
            $this->acting->run($this->mine, 'stranger' === $who ? $this->stranger : $this->reader, 'product.write', static function (Company $company) use (&$ran): null {
                $ran = true;

                return null;
            });
            self::fail('The work ran for someone the company does not let do it.');
        } catch (NoLongerActing $refused) {
            self::assertSame(NoLongerActing::NOT_A_MEMBER, $refused->reason);
        }

        self::assertFalse($ran);
        self::assertSame(['Ours', 'Theirs only'], $this->categoryNames());
    }

    public function testAMemberWhoLeftSinceIsRefused(): void
    {
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $this->member->toRfc4122()]) ?? self::fail('No membership.');
        $this->em->remove($membership);
        $this->em->flush();

        $this->expectExceptionObject(new NoLongerActing(NoLongerActing::NOT_A_MEMBER));

        $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $company): null => null);
    }

    public function testAClosedCompanyKeepsOnlyWhatItKeepsOpen(): void
    {
        $company = $this->em->find(Company::class, $this->mine) ?? self::fail('No company.');
        $company->closeDown($this->now, $this->now->modify('+10 years'), $this->now->modify('+7 days'));
        $this->em->flush();

        try {
            $this->acting->run($this->mine, $this->member, 'product.write', static fn (Company $company): null => null);
            self::fail('A closed company let a write run.');
        } catch (NoLongerActing $refused) {
            self::assertSame(CompanyGuard::COMPANY_CLOSED, $refused->reason);
        }
        self::assertSame('read', $this->acting->run($this->mine, $this->member, 'product.read', static fn (Company $company): string => 'read'));
    }

    /** @return list<string> */
    private function categoryNames(): array
    {
        $names = \array_map(static fn (ProductCategory $category): string => $category->getName(), $this->em->getRepository(ProductCategory::class)->findAll());
        sort($names);

        return $names;
    }
}
