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
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company requires, or stops requiring, a second factor of its members (docs/SPEC.md § 3 Auth). The requirement is
 * read across every membership an account holds, so switching it on holds back each member without a factor until
 * they enrol, whichever company their session works in. Only a change is saved and audited.
 */
final readonly class RequireSecondFactor implements DeclaresAuditActions
{
    public const string CHANGED = 'company.mfa_required_changed';

    public function __construct(
        private CompanyRepository $companies,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
    ) {
    }

    /** @param \Closure(): void $prove asks for a recent proof, or throws: called once the row held says the requirement really ends */
    public function handle(Company $company, bool $required, ?Uuid $actorUserId, \Closure $prove): Company
    {
        return $this->transactions->run(function () use ($company, $required, $actorUserId, $prove): Company {
            $company = $this->companies->lockedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
            // Judged on the row held: one read before another save would say there is nothing to end, and end it unproved.
            if ($company->isMfaRequired() && !$required) {
                $prove();
            }
            if ($company->requireMfa($required, $this->clock->now())) {
                $this->companies->save($company);
                $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::CHANGED, $actorUserId, ['required' => $required], $company->getId()));
            }

            return $company;
        });
    }

    public function auditActions(): array
    {
        return [
            self::CHANGED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
