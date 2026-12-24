<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Company\CompanyChanges;
use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Application\Company\CreateCompany;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Invitation\WithdrawInvitation;
use App\Tenancy\Application\Member\OwnerOnly;
use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Fermer l'entreprise »: its owner, within minutes of proving again who is at the screen, closes the company down. It
 * stops working at once and its members keep reading it until the last day its country's records must be kept: its
 * preset's years, counted from the day its law starts them, plus any years the platform adds, fixed now, as is the
 * moment its owner may reopen it until, so a later change of the law's reading or of the platform's years or days
 * shortens nothing already promised. No one new comes in: its open invitations go and support's access ends. After that
 * moment the closing is final, and the nightly run removes it once its retention ends.
 */
final readonly class CloseDownCompany implements DeclaresAuditActions
{
    public const string CLOSED_DOWN = 'company.closed_down';
    public const string REOPENED = 'company.reopened';

    public function __construct(
        private CompanyRepository $companies,
        private MembershipRepository $memberships,
        private InvitationRepository $invitations,
        private SupportGrantRepository $supportGrants,
        private FiscalPresets $presets,
        private ConfirmStepUp $stepUp,
        private ClosingTerms $terms,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private Notifications $notifications,
        private ReadSetting $settings,
        private CompanyChanges $changes,
    ) {
    }

    /** @throws OwnerOnly|StepUpRequired */
    public function closeDown(Company $company, Uuid $userId): ClosedDown
    {
        $owner = $this->provedOwner($company, $userId);
        $now = $this->clock->now();
        $preset = $this->presets->get($company->getFiscalPreset());
        $extra = $this->settings->value(new SettingContext(), RetentionSettings::EXTRA_YEARS);
        if (!\is_int($extra)) {
            throw new \LogicException(\sprintf('%s is no number of years.', RetentionSettings::EXTRA_YEARS));
        }
        $retainUntil = $preset->retentionCountedFrom->lastDay($now->setTimezone(new \DateTimeZone($company->getTimezone())), $preset->retentionYears, $extra);
        $reopenUntil = $this->terms->promised($now);

        $this->transactions->run(function () use ($company, $owner, $now, $retainUntil, $reopenUntil): void {
            $company = $this->held($company);
            $company->closeDown($now, $retainUntil, $reopenUntil);
            $this->companies->save($company);
            foreach ($this->invitations->openOfCompany($company->getId(), $now) as $invitation) {
                $this->invitations->remove($invitation);
                $this->audit->record(new AuditEntry(InviteToCompany::ENTITY_TYPE, $invitation->getId(), WithdrawInvitation::WITHDRAWN, $owner->getUser()->getId(), ['role' => $invitation->getRoleName()], $company->getId()));
            }
            // By the clock as the company is held: one opened while this waited for its row began after `$now`.
            $held = $this->clock->now();
            foreach ($this->supportGrants->allLiveIn($company->getId(), $held) as $grant) {
                $grant->end($owner->getUser(), $held);
                $this->supportGrants->save($grant);
                // As the support page's own end is: the log says how long the operators could read the company.
                $this->audit->record(new AuditEntry(ManageSupportAccess::ENTITY_TYPE, $grant->getId(), ManageSupportAccess::ENDED, $owner->getUser()->getId(), ['fields' => ['endsAt']], $company->getId()));
            }
            $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::CLOSED_DOWN, $owner->getUser()->getId(), ['retainUntil' => $retainUntil->format('Y-m-d')], $company->getId()));
            $this->changes->said($company, self::CLOSED_DOWN);
            // Everyone else working there would otherwise find out from a refused save.
            $this->tellTheOthers($company, self::CLOSED_DOWN, $owner, [
                'reopen_until' => $reopenUntil->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d H:i'),
                'retain_until' => $retainUntil->format('Y-m-d'),
            ]);
        });

        return new ClosedDown($retainUntil, $reopenUntil);
    }

    /** @throws OwnerOnly|StepUpRequired|ReopenPeriodOver|NotClosedDown */
    public function reopen(Company $company, Uuid $userId): void
    {
        $owner = $this->owner($company, $userId);
        $now = $this->clock->now();
        // Refused before a proof is asked: one given for a reopening that cannot happen would be asked for nothing.
        $this->refuseWhatCannotReopen($company, $now);
        $this->proved($userId);

        $this->transactions->run(function () use ($company, $owner, $now): void {
            // Again on the held row: never as a read from before another save.
            $company = $this->held($company);
            $this->refuseWhatCannotReopen($company, $now);
            $company->reopen($now);
            $this->companies->save($company);
            $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::REOPENED, $owner->getUser()->getId(), [], $company->getId()));
            $this->changes->said($company, self::REOPENED);
            $this->tellTheOthers($company, self::REOPENED, $owner, []);
        });
    }

    /** @param array<string, string> $details */
    private function tellTheOthers(Company $company, string $type, Membership $owner, array $details): void
    {
        $this->notifications->publish(new Notification(
            'company:'.$company->getId()->toRfc4122(),
            $type,
            ['company' => $company->getName(), 'by' => $owner->getUser()->getDisplayName(), ...$details],
            actorId: $owner->getUser()->getId()->toRfc4122(),
        ));
    }

    /** @throws NotClosedDown|ReopenPeriodOver */
    private function refuseWhatCannotReopen(Company $company, \DateTimeImmutable $now): void
    {
        $reopenUntil = $this->terms->reopenUntil($company) ?? throw new NotClosedDown('Only a closed company is reopened.');
        if ($now > $reopenUntil) {
            throw new ReopenPeriodOver('The days to take the closing back are over.');
        }
    }

    /** @throws OwnerOnly|StepUpRequired */
    private function provedOwner(Company $company, Uuid $userId): Membership
    {
        $membership = $this->owner($company, $userId);
        $this->proved($userId);

        return $membership;
    }

    /** @throws OwnerOnly */
    private function owner(Company $company, Uuid $userId): Membership
    {
        $membership = $this->memberships->ofUserInCompany($userId, $company->getId());
        if (null === $membership || Role::OWNER !== $membership->getRole()->getName()) {
            throw new OwnerOnly('Only the owner closes the company down or reopens it.');
        }

        return $membership;
    }

    /** @throws StepUpRequired */
    private function proved(Uuid $userId): void
    {
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }
    }

    private function held(Company $company): Company
    {
        return $this->companies->lockedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
    }

    public function auditActions(): array
    {
        return [
            self::CLOSED_DOWN => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::REOPENED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
