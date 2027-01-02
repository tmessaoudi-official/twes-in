<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Audit\Domain\Model\AuditLog;
use App\Demo\Domain\Model\DemoMail;
use App\Demo\Domain\Model\DemoSandbox;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\PasswordAddressLock;
use App\Identity\Domain\Model\PasswordReset;
use App\Identity\Domain\Model\RecoveryCodeEntry;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserSession;
use App\Inbox\Domain\Model\InboxItem;
use App\Inbox\Domain\Model\NotificationPreference;
use App\Legal\Domain\Model\LegalText;
use App\Settings\Domain\Model\Setting;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Model\Signup;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Texts\Domain\Model\TextOverride;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/SPEC.md § 3 Tenancy: every business table carries `company_id`. Read from the Doctrine mapping, not the source,
 * so a column the naming strategy names counts as much as one written out.
 */
final class CompanyColumnTest extends KernelTestCase
{
    /** What has no company by design, and why. */
    private const array WITHOUT_COMPANY = [
        Company::class => 'the tenant itself',
        User::class => 'an account belongs to no company; memberships attach it to several',
        Signup::class => 'a request for a company that does not exist yet',
        Passkey::class => "one of an account's second factors",
        EmailChange::class => 'a new address an account asked for, which belongs to no company',
        PasswordReset::class => 'a link to an account, which belongs to no company',
        PasswordAddressLock::class => "an account's wrong guesses from one address, which belong to no company",
        UserSession::class => 'a browser an account is signed in on, which belongs to no company',
        RecoveryCodeEntry::class => "one of an account's second factors",
        CustomerTaxRegime::class => "a country preset's reference data, which no company edits",
        LegalText::class => "the platform's own legal pages, the same for every company",
        DemoMail::class => 'a mail kept for a demo sandbox, reached only through the sandbox, which names its company',
    ];

    /** What carries a company_id the company filter leaves alone, and why. */
    private const array NOT_SCOPED = [
        DemoSandbox::class => 'company_id is null until the worker opens its company; read across companies, by the worker and by a visitor\'s claim',
        Membership::class => 'attaches an account to each of its companies, and is read across them: the switcher, the second-factor rule',
        SupportGrant::class => "an owner's « Accès support », read across companies by an operator's switcher and before a company is resolved",
        Role::class => 'company_id is null for the built-in roles every company shares',
        Setting::class => 'company_id is null for platform settings',
        TextOverride::class => 'company_id is null for the installation\'s texts',
        AuditLog::class => "company_id is null for platform events and an account's own",
        InboxItem::class => 'company_id is null for notifications that concern no company',
        NotificationPreference::class => "a person's own choice, read across their companies; company_id is null for a kind about the account",
    ];

    public function testEveryEntityCarriesACompanyIdUnlessItHasNoCompanyByDesign(): void
    {
        $missing = [];
        $all = $this->allMetadata();
        foreach ($all as $metadata) {
            if (!isset(self::WITHOUT_COMPANY[$metadata->getName()]) && null === self::companyColumnNullable($metadata)) {
                $missing[] = $metadata->getName();
            }
        }

        self::assertGreaterThan(30, \count($all), 'the mapping lists the entities');
        self::assertSame([], $missing, 'these entities carry no company_id');
    }

    public function testEveryEntityWithItsOwnCompanyIsScopedByTheCompanyFilterUnlessNamed(): void
    {
        $unscoped = [];
        $misMarked = [];
        $scoped = 0;
        foreach ($this->allMetadata() as $metadata) {
            $class = $metadata->getName();
            $named = \array_key_exists($class, self::NOT_SCOPED);
            $nullable = self::companyColumnNullable($metadata);
            $owned = is_a($class, CompanyOwned::class, true);
            $scoped += $owned ? 1 : 0;
            if ($owned && (false !== $nullable || $named)) {
                $misMarked[] = $class;
            }
            if (!$owned && null !== $nullable && !$named) {
                $unscoped[] = $class;
            }
        }

        self::assertSame([], $unscoped, 'these entities hold a company of their own and are not CompanyOwned');
        self::assertSame([], $misMarked, 'these entities are CompanyOwned without a non-null company_id, or are named as not scoped');
        self::assertGreaterThanOrEqual(27, $scoped, 'the business entities are CompanyOwned');
        foreach (array_keys(self::NOT_SCOPED) as $class) {
            self::assertTrue(class_exists($class), "$class is still a class");
        }
    }

    public function testTheExemptionsAreEntitiesThatReallyHaveNoCompany(): void
    {
        $names = \array_map(static fn (ClassMetadata $metadata): string => $metadata->getName(), $this->allMetadata());
        foreach (array_keys(self::WITHOUT_COMPANY) as $class) {
            self::assertContains($class, $names, "$class is still an entity");
        }
        foreach ($this->allMetadata() as $metadata) {
            if (isset(self::WITHOUT_COMPANY[$metadata->getName()])) {
                self::assertNull(self::companyColumnNullable($metadata), $metadata->getName().' has a company_id after all: drop its exemption');
            }
        }
    }

    /**
     * Whether the entity's company_id column accepts null, or null when it has no such column.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function companyColumnNullable(ClassMetadata $metadata): ?bool
    {
        foreach ($metadata->fieldMappings as $field) {
            if ('company_id' === $field->columnName) {
                return (bool) $field->nullable;
            }
        }
        foreach ($metadata->associationMappings as $association) {
            if (!$association instanceof ToOneOwningSideMapping) {
                continue;
            }
            foreach ($association->joinColumns as $joinColumn) {
                if ('company_id' === $joinColumn->name) {
                    return $joinColumn->nullable ?? true;
                }
            }
        }

        return null;
    }

    /** @return list<ClassMetadata<object>> */
    private function allMetadata(): array
    {
        self::bootKernel();

        return static::getContainer()->get(EntityManagerInterface::class)->getMetadataFactory()->getAllMetadata();
    }
}
