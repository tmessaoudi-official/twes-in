<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Approval;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Settings\Application\PlatformSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Application\Company\CompanyChanges;
use App\Tenancy\Application\Company\CompanyNameTaken;
use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Application\Company\CreateCompany;
use App\Tenancy\Domain\Exception\SuspensionReasonUnchanged;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * An operator's decision on a company (docs/SPEC.md § 7, 2026-09-15, 2026-10-27 21:37). Approving opens one that waits
 * or was refused and tells its owners it is approved; opening again one that was suspended restores its access and
 * tells them so, never that it was approved. Rejecting refuses one never opened and suspends one that was, recorded as
 * such, with the reason the operator gave if any, which the owners' mail and their sign-in page say. A decision the
 * company already carries changes nothing: no second mail, no second audit entry.
 */
final readonly class DecideCompanyApproval implements DeclaresAuditActions
{
    public const string APPROVED = 'company.approved';
    public const string REJECTED = 'company.rejected';
    /** An open company closed by an operator, whose suspend stays available at any time (docs/SPEC.md § 7, 2026-09-17). */
    public const string SUSPENDED = 'company.suspended';
    /** A suspended company opened again: its access is back, which is not its approval. */
    public const string RESTORED = 'company.restored';
    /** A suspended company's reason said anew by a second « Suspendre », where the operators have it so. */
    public const string REASON_CHANGED = 'company.suspension_reason_changed';

    public function __construct(
        private CompanyRepository $companies,
        private MembershipRepository $memberships,
        private CompanyDecisionMails $mails,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private ReadSetting $settings,
        private CompanyChanges $changes,
    ) {
    }

    /**
     * @throws CompanyNotFound
     * @throws CompanyNameTaken another company took the name of one refused, which gave it back
     */
    public function approve(Uuid $companyId, Uuid $operatorId): Company
    {
        // Decided on the row held, never on an earlier read: a suspension saved in between is what is approved.
        return $this->transactions->run(function () use ($companyId, $operatorId): Company {
            $company = $this->heldCompany($companyId);
            if ($company->isActive()) {
                return $company;
            }
            if (Company::STATUS_SUSPENDED === $company->getStatus() && !$company->wasOpened()) {
                $this->companies->holdName($company->getName());
                if ($this->companies->nameIsTaken($company->getName(), $company->getId())) {
                    throw new CompanyNameTaken(\sprintf('A company named "%s" was opened since this one was refused.', $company->getName()));
                }
            }
            $from = $company->getStatus();
            $action = $company->wasOpened() ? self::RESTORED : self::APPROVED;
            $company->activate($this->clock->now());
            $this->companies->save($company);
            $this->record($company, $action, $from, $operatorId);
            // Queued with the decision, never sent after it: a mail server out of reach then would fail a decision made.
            $this->tellOwners($company, self::RESTORED === $action ? CompanyDecision::Restored : CompanyDecision::Approved, null);

            return $company;
        });
    }

    /**
     * Refuses a company never opened or suspends one that was; a company already suspended keeps its reason, unless the
     * operators have a second « Suspendre » say it anew (`approval.resuspend_updates_reason`), when another reason
     * replaces it and its owners are told again; the reason it already has is refused then, as nothing would change.
     *
     * @throws CompanyNotFound
     * @throws SuspensionReasonUnchanged
     */
    public function reject(Uuid $companyId, Uuid $operatorId, ?string $reason = null): Company
    {
        $reason = null === $reason ? null : TypedText::trimmed($reason);
        $reason = '' === $reason ? null : $reason;

        return $this->transactions->run(function () use ($companyId, $operatorId, $reason): Company {
            $company = $this->heldCompany($companyId);
            if (Company::STATUS_SUSPENDED === $company->getStatus()) {
                if (!$this->reasonSaidAnew()) {
                    return $company;
                }
                if ($reason === $company->getSuspensionReason()) {
                    throw new SuspensionReasonUnchanged('The company is already suspended with this reason.');
                }
                $company->changeSuspensionReason($reason);
                $this->companies->save($company);
                $this->record($company, self::REASON_CHANGED, Company::STATUS_SUSPENDED, $operatorId);
                // A refused company is held as suspended too: its owners hear its refusal again, never a suspension.
                $this->tellOwners($company, $company->wasOpened() ? CompanyDecision::Suspended : CompanyDecision::Refused, $reason);

                return $company;
            }
            $from = $company->getStatus();
            $action = $company->wasOpened() ? self::SUSPENDED : self::REJECTED;
            $company->suspend($this->clock->now(), $reason);
            $this->companies->save($company);
            $this->record($company, $action, $from, $operatorId);
            $this->tellOwners($company, self::SUSPENDED === $action ? CompanyDecision::Suspended : CompanyDecision::Refused, $reason);

            return $company;
        });
    }

    private function reasonSaidAnew(): bool
    {
        return true === $this->settings->value(new SettingContext(), PlatformSettings::RESUSPEND_UPDATES_REASON);
    }

    /** A company an operator made waits for its first owner, so a decision on it reaches nobody. */
    private function tellOwners(Company $company, CompanyDecision $decision, ?string $reason): void
    {
        foreach ($this->memberships->ofCompany($company->getId()) as $membership) {
            if (Role::OWNER === $membership->getRole()->getName()) {
                $this->mails->queue($company->getId(), $membership->getUser()->getId(), $decision, $reason);
            }
        }
    }

    private function heldCompany(Uuid $companyId): Company
    {
        return $this->companies->lockedOfId($companyId) ?? throw new CompanyNotFound('No such company.');
    }

    private function record(Company $company, string $action, string $from, Uuid $operatorId): void
    {
        $this->audit->record(new AuditEntry(
            CreateCompany::ENTITY_TYPE,
            $company->getId(),
            $action,
            $operatorId,
            ['from' => $from, 'status' => $company->getStatus()],
            $company->getId(),
        ));
        $this->changes->said($company, $action);
    }

    public function auditActions(): array
    {
        return [
            self::APPROVED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::REJECTED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::SUSPENDED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::RESTORED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::REASON_CHANGED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
