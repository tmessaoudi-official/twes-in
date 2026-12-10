<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Identity\Application\PasswordHasher;
use App\Identity\Application\SecretCipher;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Mfa\OtphpTotpCodes;
use App\Tenancy\Application\Seed\InvalidOperatorTotpSecret;
use App\Tenancy\Application\Seed\OperatorPasswordRequired;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tenancy\Application\Seed\SeedRequest;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryCustomerTaxRegimes;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryRoles;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SeedPlatformTest extends TestCase
{
    private InMemoryRoles $roles;
    private InMemoryUsers $users;
    private InMemoryCompanies $companies;
    private InMemoryMemberships $memberships;
    private InMemoryTaxComponents $components;
    private InMemoryCustomerTaxRegimes $regimes;
    private \App\Tests\Support\InMemoryEstablishments $establishments;
    private SeedPlatform $seed;

    protected function setUp(): void
    {
        $this->roles = new InMemoryRoles();
        $this->users = new InMemoryUsers();
        $this->companies = new InMemoryCompanies();
        $this->memberships = new InMemoryMemberships();
        $this->components = new InMemoryTaxComponents();
        $this->regimes = new InMemoryCustomerTaxRegimes();
        $this->establishments = new \App\Tests\Support\InMemoryEstablishments();
        $hasher = new class implements PasswordHasher {
            public function hash(string $plainPassword): string
            {
                return 'hashed:'.$plainPassword;
            }

            public function verify(string $hash, string $plainPassword): bool
            {
                return 'hashed:'.$plainPassword === $hash;
            }
        };
        $clock = new MockClock('2026-09-09 12:00:00');
        $presets = ShippedFiscalPresets::presets();
        $this->seed = new SeedPlatform(
            $this->roles,
            $this->users,
            $this->companies,
            $this->memberships,
            $hasher,
            new class implements SecretCipher {
                public function encrypt(string $plain): string
                {
                    return 'sealed:'.$plain;
                }

                public function decrypt(string $cipher): string
                {
                    return substr($cipher, \strlen('sealed:'));
                }
            },
            new OtphpTotpCodes(),
            new SyncCustomerTaxRegimes($presets, $this->regimes, $clock),
            new ProvisionCompany($presets, $this->components, new InMemoryUnits(), $this->establishments, new \App\Tests\Support\InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), $clock),
            $clock,
        );
    }

    public function testARoleWhosePermissionsChangedIsBroughtUpToDate(): void
    {
        // A database seeded by an earlier release carries an older permission set; the next release adds one.
        $this->roles->save(new Role(Role::ADMIN, ['company.read'], null, new \DateTimeImmutable()));

        $created = $this->seed->seed($this->request(password: 'secret'));

        self::assertSame(SeedPlatform::BUILT_IN_ROLES[Role::ADMIN], $this->roles->builtIn(Role::ADMIN)?->getPermissions());
        self::assertContains('role admin updated', $created);
    }

    public function testTheBuiltInRolesReachTheFiscalSetup(): void
    {
        self::assertContains('fiscal.write', SeedPlatform::BUILT_IN_ROLES[Role::ADMIN]);
        self::assertContains('fiscal.read', SeedPlatform::BUILT_IN_ROLES[Role::MEMBER]);
        self::assertNotContains('fiscal.write', SeedPlatform::BUILT_IN_ROLES[Role::MEMBER]);
    }

    /** An admin reads what a product costs; a member, who may be at the till in front of a customer, does not. */
    /**
     * The clerk sells and takes the goods delivered: invoices issued and paid, delivery notes and quotes drafted, customers
     * added and revised, products and stock read, goods received against an order; no credit note, no validation, no
     * deleting or merging a customer, no cost, no settings, users or roles. The member keeps what it held before the clerk was folded into it, and both draft quotes as they draft
     * delivery notes; the member also drafts and sends the orders to vendors.
     */
    public function testTheClerkHoldsExactlyWhatSellingTakesAndTheMemberWhatItHeldBefore(): void
    {
        // Each family's remove beside the write held, so removing stays where it was before it had a right of its own; the
        // clerk still adds customers without removing them.
        self::assertSame(['company.read', 'invoice.read', 'invoice.summary.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'payment.write', 'payment.remove', 'customer.read', 'customer.write', 'product.read', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'quote.read', 'quote.write', 'quote.remove', 'stock.read', 'purchase.read', 'purchase.receive'], SeedPlatform::BUILT_IN_ROLES[Role::CLERK]);
        self::assertSame(['company.read', 'invoice.read', 'invoice.summary.read', 'invoice.write', 'invoice.remove', 'customer.read', 'customer.write', 'customer.remove', 'product.read', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'quote.read', 'quote.write', 'quote.remove', 'stock.read', 'vendor.read', 'expense.read', 'purchase.read', 'purchase.write', 'purchase.remove', 'fiscal.read'], SeedPlatform::BUILT_IN_ROLES[Role::MEMBER]);
    }

    /**
     * The accountant reads the books and takes them away, and changes nothing: documents, the parties they name, the
     * expenses and the fiscal setup are read, the journals exported; no product, stock, cost, member or setting.
     */
    public function testTheAccountantReadsTheBooksExportsThemAndWritesNothing(): void
    {
        $accountant = SeedPlatform::BUILT_IN_ROLES[Role::ACCOUNTANT];

        self::assertSame(['company.read', 'invoice.read', 'invoice.summary.read', 'delivery_note.read', 'quote.read', 'customer.read', 'vendor.read', 'expense.read', 'purchase.read', 'fiscal.read', 'accounting.export'], $accountant);
        self::assertSame([], array_values(array_filter($accountant, static fn (string $permission): bool => !str_ends_with($permission, '.read') && 'accounting.export' !== $permission)), 'nothing it holds writes');
    }

    public function testOnlyTheAdminReadsCosts(): void
    {
        self::assertContains('product.cost.read', SeedPlatform::BUILT_IN_ROLES[Role::ADMIN]);
        self::assertNotContains('product.cost.read', SeedPlatform::BUILT_IN_ROLES[Role::MEMBER]);
    }

    public function testARoleThatAlreadyMatchesIsLeftAlone(): void
    {
        $this->seed->seed($this->request(password: 'secret'));

        $created = $this->seed->seed($this->request(password: 'secret'));

        self::assertSame([], $created);
        self::assertCount(5, $this->roles->roles);
    }

    public function testACustomCompanyRoleWithABuiltInNameIsNotTouched(): void
    {
        $company = new \App\Tenancy\Domain\Model\Company('Other', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $custom = new Role(Role::ADMIN, ['company.read'], $company, new \DateTimeImmutable());
        $this->roles->save($custom);

        $this->seed->seed($this->request(password: 'secret'));

        self::assertSame(['company.read'], $custom->getPermissions());
    }

    public function testItCreatesTheRolesTheOperatorTheCompanyTheOwnershipAndTheFiscalRows(): void
    {
        $created = $this->seed->seed($this->request(password: 'secret'));

        self::assertSame([
            'role owner', 'role admin', 'role member', 'role clerk', 'role accountant', 'operator op@example.test', 'company Seeded', 'membership op@example.test owns Seeded',
            'customer tax regimes of FR', 'customer tax regimes of TN', 'tax components of Seeded', 'units of Seeded', 'establishments of Seeded', 'numbering series of Seeded',
        ], $created);
        self::assertCount(5, $this->roles->roles);
        self::assertSame(['*'], $this->roles->builtIn(Role::OWNER)?->getPermissions());
        $operator = $this->users->ofEmail(Email::fromString('op@example.test'));
        self::assertNotNull($operator);
        self::assertTrue($operator->isPlatformOperator());
        self::assertSame('hashed:secret', $operator->getPasswordHash());
        $company = $this->companies->ofName('Seeded');
        self::assertNotNull($company);
        self::assertSame('owner', $this->memberships->ofUserInCompany($operator->getId(), $company->getId())?->getRole()->getName());
        self::assertCount(6, $this->components->ofCompany($company->getId()));
        self::assertCount(8, $this->regimes->regimes);
    }

    public function testAProductionSeedMakesTheOperatorAndNoCompany(): void
    {
        $created = $this->seed->seed($this->request(password: 'secret', withCompany: false));

        self::assertSame([
            'role owner', 'role admin', 'role member', 'role clerk', 'role accountant', 'operator op@example.test',
            'customer tax regimes of FR', 'customer tax regimes of TN',
        ], $created);
        $operator = $this->users->ofEmail(Email::fromString('op@example.test'));
        self::assertNotNull($operator);
        self::assertTrue($operator->isPlatformOperator());
        self::assertSame([], $this->companies->all(), 'an operator owns no company of their own in production');
    }

    public function testEveryCompanyCreatedBeforeTheFiscalPresetsGetsItsTaxesAndUnitsOnTheNextRun(): void
    {
        // The migration records a preset for every existing company but cannot read the preset files.
        $other = new \App\Tenancy\Domain\Model\Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->companies->save($other);

        $created = $this->seed->seed($this->request(password: 'secret'));

        self::assertContains('tax components of Globex', $created);
        self::assertContains('units of Globex', $created);
        self::assertContains('establishments of Globex', $created);
        self::assertCount(1, $this->establishments->ofCompany($other->getId()));
        self::assertCount(6, $this->components->ofCompany($other->getId()));
        self::assertSame([], $this->seed->seed($this->request(password: null)));
    }

    public function testACompanySeededBeforeTheFiscalPresetsGetsItsTaxesOnTheNextRun(): void
    {
        $this->companies->save(new \App\Tenancy\Domain\Model\Company('Seeded', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable()));

        $created = $this->seed->seed($this->request(password: 'secret'));

        self::assertContains('tax components of Seeded', $created);
        self::assertNotContains('company Seeded', $created);
    }

    public function testASecondRunConverges(): void
    {
        $this->seed->seed($this->request(password: 'secret'));

        self::assertSame([], $this->seed->seed($this->request(password: null)));
        self::assertCount(5, $this->roles->roles);
        self::assertCount(1, $this->companies->companies);
    }

    public function testCreatingTheOperatorWithoutAPasswordIsRefusedBeforeAnythingIsWritten(): void
    {
        try {
            $this->seed->seed($this->request(password: null));
            self::fail('expected OperatorPasswordRequired');
        } catch (OperatorPasswordRequired) {
        }

        self::assertNull($this->users->ofEmail(Email::fromString('op@example.test')));
        self::assertCount(0, $this->companies->companies);
        self::assertSame([], $this->regimes->regimes);
    }

    public function testATotpSecretEnrolsTheOperatorsAuthenticatorWithACodeForNowStillUnspent(): void
    {
        $created = $this->seed->seed($this->request(password: 'secret', totpSecret: self::TOTP_SECRET));

        self::assertContains('authenticator for op@example.test', $created);
        $operator = $this->users->ofEmail(Email::fromString('op@example.test'));
        self::assertNotNull($operator);
        self::assertTrue($operator->hasTotp());
        self::assertSame('sealed:'.self::TOTP_SECRET, $operator->getTotpSecret());
        // Signing in right after the seed must work: the step the enrolment spent is older than the current one.
        $now = new \DateTimeImmutable('2026-09-09 12:00:00');
        $codes = new OtphpTotpCodes();
        $operator->useTotpTimestep($codes->verify(self::TOTP_SECRET, $codes->codeAt(self::TOTP_SECRET, $now), $now) ?? self::fail('the code for now is refused'), new \DateTimeImmutable());
    }

    public function testAnOperatorWhoAlreadyHasAnAuthenticatorKeepsIt(): void
    {
        $this->seed->seed($this->request(password: 'secret', totpSecret: self::TOTP_SECRET));

        $created = $this->seed->seed($this->request(password: null, totpSecret: 'MFRGGZDFMZTWQ2LKMFRGGZDFMZTWQ2LK'));

        self::assertNotContains('authenticator for op@example.test', $created);
        self::assertSame('sealed:'.self::TOTP_SECRET, $this->users->ofEmail(Email::fromString('op@example.test'))?->getTotpSecret());
    }

    public function testAnOperatorSeededEarlierWithoutOneGetsItOnTheNextRun(): void
    {
        $this->seed->seed($this->request(password: 'secret'));
        self::assertFalse($this->users->ofEmail(Email::fromString('op@example.test'))?->hasTotp());

        self::assertContains('authenticator for op@example.test', $this->seed->seed($this->request(password: null, totpSecret: self::TOTP_SECRET)));
        self::assertTrue($this->users->ofEmail(Email::fromString('op@example.test'))?->hasTotp());
    }

    public function testAMalformedTotpSecretIsRefusedBeforeAnythingIsWritten(): void
    {
        try {
            $this->seed->seed($this->request(password: 'secret', totpSecret: 'not-base32!'));
            self::fail('a malformed secret was accepted');
        } catch (InvalidOperatorTotpSecret) {
        }

        self::assertNull($this->users->ofEmail(Email::fromString('op@example.test')));
        self::assertNull($this->roles->builtIn(Role::OWNER));
    }

    private const string TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function request(?string $password, ?string $totpSecret = null, bool $withCompany = true): SeedRequest
    {
        return new SeedRequest('op@example.test', $password, 'Op', 'Seeded', 'TN', 'TND', 'fr', 'Africa/Tunis', $totpSecret, $withCompany);
    }
}
