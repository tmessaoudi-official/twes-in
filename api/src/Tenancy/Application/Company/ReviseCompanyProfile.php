<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Company;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Preset\IdentifierRules;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\ContactRules;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company revises what its documents say about it, its own name with it, one name to a company here. Its fiscal preset decides what that may be: a registration number
 * the preset does not know is refused, one it knows must have its shape, one it requires of a company must be there,
 * the VAT regime must be one the preset offers companies, and only a preset offering the débits option, or wording the
 * stamp paid on declaration, lets a company say so. A revision is audited with the names of the fields it
 * changed, not their values, so banking details never reach the audit trail.
 */
final readonly class ReviseCompanyProfile implements DeclaresAuditActions
{
    public const string REVISED = 'company.profile_revised';

    public function __construct(
        private CompanyRepository $companies,
        private FiscalPresets $presets,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private RecordVersions $versions,
        private TypedPhones $phones,
        private CompanyChanges $changes,
    ) {
    }

    /**
     * @param string|null $name the company's own, put right with the rest; null keeps the one it has
     *
     * @throws InvalidCompanyProfile
     * @throws RecordChanged
     */
    public function handle(Company $company, CompanyProfile $profile, ?Uuid $actorUserId, ?int $version = null, ?string $name = null): Company
    {
        $profile = $this->checked($company, $profile);

        return $this->transactions->run(function () use ($company, $profile, $actorUserId, $version, $name): Company {
            $company = $this->companies->lockedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
            if (null !== $version) {
                $this->versions->expect($company, $version);
            }
            $changed = $profile->differencesFrom($company->getProfile());
            $now = $this->clock->now();
            $renamed = null !== $name && $name !== $company->getName();
            if ($renamed) {
                // Held as a company opened under it holds it, so two at once never both take the name.
                $this->companies->holdName($name);
                $this->assertNameIsFree($company, $name);
                $company->rename($name, $now);
                $changed = ['name', ...$changed];
            }
            if ($company->reviseProfile($profile, $now) || $renamed) {
                $this->companies->save($company);
                $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::REVISED, $actorUserId, ['fields' => $changed], $company->getId()));
            }
            if ($renamed) {
                $this->changes->said($company, self::REVISED);
            }

            return $company;
        });
    }

    /**
     * What `handle` refuses, read before the person is asked to prove who they are for the bank details (nobody proves
     * it only to be told no); `handle` decides it again, the version under the company's lock.
     *
     * @throws InvalidCompanyProfile
     * @throws RecordChanged
     */
    public function assertMayRevise(Company $company, CompanyProfile $profile, ?int $version = null, ?string $name = null): void
    {
        $this->checked($company, $profile);
        if (null !== $name) {
            $this->assertNameIsFree($company, $name);
        }
        if (null !== $version) {
            $this->versions->expect($company, $version);
        }
    }

    /** @throws InvalidCompanyProfile */
    private function assertNameIsFree(Company $company, string $name): void
    {
        if ($name !== $company->getName() && $this->companies->nameIsTaken($name, $company->getId())) {
            throw new InvalidCompanyProfile('name', \sprintf('A company named "%s" already exists.', $name), 'company_name_taken');
        }
    }

    /**
     * The profile as it is kept, its identifiers and phone normalised.
     *
     * @throws InvalidCompanyProfile
     */
    private function checked(Company $company, CompanyProfile $profile): CompanyProfile
    {
        $preset = $this->presets->get($company->getFiscalPreset());
        $profile = $profile->withIdentifiers(IdentifierRules::normalised($preset, $profile->identifiers, IdentifierRules::COMPANY));

        if (!\in_array($profile->vatRegime, \array_map(static fn ($regime): string => $regime->code, $preset->companyVatRegimes), true)) {
            throw new InvalidCompanyProfile('vatRegime', \sprintf('The %s preset offers companies no VAT regime "%s".', $preset->country, $profile->vatRegime), 'unknown_tax_regime', ['code' => $profile->vatRegime]);
        }

        if ($profile->vatOnDebits && !$preset->invoiceFields->offersVatOnDebits()) {
            throw new InvalidCompanyProfile('vatOnDebits', \sprintf('The %s preset offers companies no option to pay VAT on the débits.', $preset->country), 'unknown_choice');
        }

        if ($profile->stampOnDeclaration && !$preset->invoiceFields->offersStampOnDeclaration()) {
            throw new InvalidCompanyProfile('stampOnDeclaration', \sprintf('The %s preset words no stamp paid on declaration.', $preset->country), 'unknown_choice');
        }

        $refusal = IdentifierRules::refusal($preset, $profile->identifiers, IdentifierRules::COMPANY);
        if (null !== $refusal) {
            throw new InvalidCompanyProfile($refusal->field, $refusal->message, $refusal->reason, $refusal->params);
        }

        // Read by the company's own country; kept as E.164, judged only once it changes. A company has no « À vérifier »
        // of its own: a number outside the ones handed out is kept, its owner being the one who knows it.
        $kept = $this->phones->kept($profile->phone, $company->getProfile()->phone, $company->getCountryCode());
        if (null !== $kept->refusal) {
            throw new InvalidCompanyProfile('phone', $kept->refusal->message, $kept->refusal->reason, $kept->refusal->params);
        }
        $profile = $profile->withPhone($kept->phone);
        // The address too is held to its rule once it changes (row 208): the form leaves a revision's address to this.
        $email = null === $profile->email || $profile->email === $company->getProfile()->email ? null : ContactRules::email($profile->email);
        if (null !== $email) {
            throw new InvalidCompanyProfile('email', $email->message, $email->reason, $email->params);
        }

        return $profile;
    }

    public function auditActions(): array
    {
        return [
            self::REVISED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
