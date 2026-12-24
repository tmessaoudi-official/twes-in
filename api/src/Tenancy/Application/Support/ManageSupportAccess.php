<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Support;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\User;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Domain\Exception\InvalidSupportReason;
use App\Tenancy\Domain\Exception\InvalidSupportWindow;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The owner's side of « Accès support »: open the company to the platform's operators for an hour, a day or three, and
 * close it early. Only the owner, whatever a custom role grants: letting someone outside the company read all of it is
 * the owner's to decide, and the owner proves who is at the screen again to open it (docs/SPEC.md § 7, the step-up
 * list); closing it asks nothing. Every grant and every end is in the activity log, and the other owners are told of it.
 */
final readonly class ManageSupportAccess implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'support_grant';
    public const string GRANTED = 'support_access.granted';
    public const string ENDED = 'support_access.ended';

    public function __construct(
        private MembershipRepository $memberships,
        private SupportGrantRepository $grants,
        private AuditTrail $audit,
        private Notifications $notifications,
        private Transactions $transactions,
        private ClockInterface $clock,
        private ConfirmStepUp $stepUp,
        private SupportWindows $windows,
        private SupportAccess $access,
        private CompanyRepository $companies,
    ) {
    }

    /** The windows offered and the one offered first, for the support page. */
    public function windows(): SupportWindows
    {
        return $this->windows;
    }

    /**
     * Whom the owner may name, the operators a grant would let in: the support page offers them by name.
     *
     * @return list<User>
     *
     * @throws OwnerOnly
     */
    public function operators(Company $company, Uuid $userId): array
    {
        $this->owner($company, $userId);

        return $this->access->operatorsFor($company->getId());
    }

    /** @throws OwnerOnly */
    public function current(Company $company, Uuid $userId): ?SupportGrant
    {
        $this->owner($company, $userId);

        return $this->grants->liveIn($company->getId(), $this->clock->now());
    }

    /**
     * Opens a new window from now, to every operator or to the one named; one still live is ended first, the company's row
     * held so that no other opens beside it, so there is only ever one, and an operator it no longer names is out on their next request. What the person can fix, the owner, the
     * window and whom it opens to, is said before the proof is asked.
     *
     * @throws OwnerOnly
     * @throws InvalidSupportWindow
     * @throws InvalidSupportReason
     * @throws InvalidSupportOperator
     * @throws StepUpRequired
     * @throws CompanyNotFound        when the company was closed meanwhile
     */
    public function grant(Company $company, Uuid $userId, mixed $hours, mixed $reason = null, mixed $operator = null): SupportGrant
    {
        $owner = $this->owner($company, $userId);
        if (!\is_int($hours)) {
            throw new InvalidSupportWindow('Support access lasts a whole number of hours.');
        }
        if (null !== $reason && !\is_string($reason)) {
            throw new InvalidSupportReason('What is wrong is said in words.');
        }
        $operator = $this->named($company, $operator);
        $from = fn (\DateTimeImmutable $now): SupportGrant => new SupportGrant($company, $owner, $hours, $now, $reason, $this->windows->offered, $operator);
        // Judged now, before the proof; the window opened is the one drawn up once the company is held.
        $from($this->clock->now());
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }

        return $this->transactions->run(function () use ($company, $owner, $from): SupportGrant {
            if (!$this->held($company)->isActive()) {
                throw new CompanyNotFound('No such company.');
            }
            // The clock as the company is held: a window opened while this one waited for the row began after it asked.
            $now = $this->clock->now();
            $grant = $from($now);
            $this->endLive($company, $owner, $now);
            $this->grants->save($grant);
            $this->record($grant, self::GRANTED, $owner);
            $this->tellTheCompany($grant, self::GRANTED, $owner);

            return $grant;
        });
    }

    /** @throws OwnerOnly */
    public function end(Company $company, Uuid $userId): void
    {
        $owner = $this->owner($company, $userId);
        $this->transactions->run(function () use ($company, $owner): void {
            $this->held($company);
            $ended = $this->endLive($company, $owner, $this->clock->now());
            if (null !== $ended) {
                $this->tellTheCompany($ended, self::ENDED, $owner);
            }
        });
    }

    /** Ends every window still live, the company's row held; the one that would have ended last is what its access was. */
    private function endLive(Company $company, User $owner, \DateTimeImmutable $now): ?SupportGrant
    {
        $live = $this->grants->allLiveIn($company->getId(), $now);
        foreach ($live as $grant) {
            $grant->end($owner, $now);
            $this->grants->save($grant);
            $this->record($grant, self::ENDED, $owner);
        }

        return $live[0] ?? null;
    }

    /** @throws CompanyNotFound */
    private function held(Company $company): Company
    {
        return $this->companies->lockedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
    }

    /**
     * The operator named, found among those a grant would let in, so a grant never names someone it opens to no one.
     *
     * @throws InvalidSupportOperator
     */
    private function named(Company $company, mixed $operator): ?User
    {
        if (null === $operator) {
            return null;
        }
        if (\is_string($operator) && Uuid::isValid($operator)) {
            foreach ($this->access->operatorsFor($company->getId()) as $able) {
                if ($able->getId()->equals(Uuid::fromString($operator))) {
                    return $able;
                }
            }
        }

        throw new InvalidSupportOperator('Support access opens to an operator it lets in, or to every operator.');
    }

    /** @throws OwnerOnly */
    private function owner(Company $company, Uuid $userId): User
    {
        $membership = $this->memberships->ofUserInCompany($userId, $company->getId());
        if (null === $membership || Role::OWNER !== $membership->getRole()->getName()) {
            throw new OwnerOnly('Only the owner opens the company to support.');
        }

        return $membership->getUser();
    }

    private function record(SupportGrant $grant, string $action, User $owner): void
    {
        $fields = ['endsAt'];
        if (self::GRANTED === $action && null !== $grant->getReason()) {
            $fields[] = 'reason';
        }
        if (self::GRANTED === $action && null !== $grant->getOperator()) {
            $fields[] = 'operator';
        }
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $grant->getId(), $action, $owner->getId(), ['fields' => $fields], $grant->getCompany()->getId()));
    }

    /** Told to whom the company chose, its owners unless it widened that, but the one who opened or closed it. */
    private function tellTheCompany(SupportGrant $grant, string $type, User $actor): void
    {
        $company = $grant->getCompany();
        $this->notifications->publish(new Notification(
            'company:'.$company->getId()->toRfc4122(),
            $type,
            ['company' => $company->getName(), 'by' => $actor->getDisplayName(), 'until' => $grant->getEndsAt()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d H:i')],
            actorId: $actor->getId()->toRfc4122(),
        ));
    }

    public function auditActions(): array
    {
        return [
            self::ENDED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::GRANTED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
