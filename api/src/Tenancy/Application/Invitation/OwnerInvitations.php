<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Invitation;

use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\MembershipRepository;

/**
 * Whether an invitation to own a company still stands. The platform gives a company the owner it lacks and no other:
 * once it has one, the next are its owners' to invite, so what was sent before, by whoever is not of the company, no
 * longer works. A company still waiting that has an owner signed up by itself: only its approval opens it, and only its
 * owner's own invitations, once it is open, give it another.
 */
final readonly class OwnerInvitations
{
    public function __construct(private MembershipRepository $memberships)
    {
    }

    /** Read under the company's row when the answer decides a join: two accepted at once are then judged one after the other. */
    public function stands(Invitation $invitation): bool
    {
        $company = $invitation->getCompany();
        if (Role::OWNER !== $invitation->getRole()?->getName() || [] === $this->memberships->ownersOfCompanies([$company->getId()])) {
            return true;
        }
        if (Company::STATUS_PENDING === $company->getStatus()) {
            return false;
        }
        $sender = $invitation->getInvitedBy();

        // One nobody is left to answer for is not taken either; someone of the company who left since had the right to send it.
        return null !== $sender && (!$sender->isPlatformOperator() || null !== $this->memberships->ofUserInCompany($sender->getId(), $company->getId()));
    }
}
