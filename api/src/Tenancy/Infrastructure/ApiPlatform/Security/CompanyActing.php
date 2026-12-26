<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\Security;

use App\Licensing\Application\CompanyAccess;
use App\Licensing\Domain\ValueObject\Access;
use App\Tenancy\Application\Support\SupportAccess;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Whether an account may act in a company under a permission, judged the one way wherever it is asked: by the guard for
 * the person at the screen, and by the worker for the person who handed it a job, judged again when the job runs, since
 * their role, the company or its subscription may have changed meanwhile.
 *
 * Two questions, asked in this order by both: whether the company is the account's business at all (no is answered as a
 * company that does not exist), then what the company refuses whoever asks (closed down, an unpaid subscription), which
 * only a member is told.
 */
final readonly class CompanyActing
{
    public function __construct(
        private MembershipRepository $memberships,
        private CompanyAccess $access,
        private SupportAccess $support,
    ) {
    }

    /** Whether the account's role in the company grants the permission, or the owner's support grant lets them read. */
    public function roleGrants(Company $company, Uuid $accountId, string $permission): bool
    {
        // A closed company is still its members', to read: what it keeps open is refusal()'s to judge.
        if (!$company->isActive() && !$company->isClosedDown()) {
            return false;
        }
        $role = $this->memberships->ofUserInCompany($accountId, $company->getId())?->getRole();
        if (null !== $role) {
            return $role->grants($permission);
        }

        return $company->isActive() && SupportAccess::permits($permission) && null !== $this->support->grantOf($accountId, $company->getId());
    }

    /**
     * Whether the account is one of the company's members, whatever its role grants, or reads it under the owner's support
     * grant: what belongs to everyone working there (their own choices, the company's own words) asks no right of a role.
     */
    public function isWithin(Company $company, Uuid $accountId): bool
    {
        if (!$company->isActive() && !$company->isClosedDown()) {
            return false;
        }

        return null !== $this->memberships->ofUserInCompany($accountId, $company->getId())
            || ($company->isActive() && null !== $this->support->grantOf($accountId, $company->getId()));
    }

    /**
     * Why the company refuses the permission whoever asks, null when it does not: a closed company keeps open only what
     * it lists, and an unpaid subscription past its grace period leaves its members read-only or locked. The requested
     * permission is what is judged, so an owner's "*" passes nothing the subscription refuses.
     *
     * @return CompanyGuard::COMPANY_CLOSED|CompanyGuard::SUBSCRIPTION_READ_ONLY|CompanyGuard::SUBSCRIPTION_LOCKED|null
     */
    public function refusal(Company $company, string $permission): ?string
    {
        // A closed company pays for nothing any more, so its subscription is no longer judged: what it keeps open is.
        if ($company->isClosedDown()) {
            return $company->permitsWhileClosedDown($permission) ? null : CompanyGuard::COMPANY_CLOSED;
        }
        $access = $this->access->accessOf($company->getId());
        if ($access->permits($permission)) {
            return null;
        }

        return Access::Locked === $access ? CompanyGuard::SUBSCRIPTION_LOCKED : CompanyGuard::SUBSCRIPTION_READ_ONLY;
    }
}
