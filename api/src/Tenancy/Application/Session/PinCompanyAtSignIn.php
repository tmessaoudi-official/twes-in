<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Session;

use App\Tenancy\Application\Member\NotAMember;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Symfony\Component\Uid\Uuid;

/**
 * « Entreprise à l’ouverture » (docs/SPEC.md § 7, 2026-09-25 09:03): the company every sign-in of this person opens, or
 * none, meaning the one they last worked in. A person's own choice, so it needs no permission beyond belonging.
 */
final readonly class PinCompanyAtSignIn
{
    /**
     * @param int $companiesRead how many of a person's companies are read (app.companies.per_person): more than one
     *                           person plausibly works in, as the switcher reads them
     */
    public function __construct(private MembershipRepository $memberships, private int $companiesRead)
    {
    }

    /** @throws NotAMember */
    public function to(Uuid $userId, ?Uuid $companyId): void
    {
        if (null !== $companyId && null === $this->memberships->ofUserInCompany($userId, $companyId)) {
            throw new NotAMember(\sprintf('%s is not a member of that company.', $userId->toRfc4122()));
        }

        // Unpin before pinning: the database keeps one pin per person, and each save is its own flush.
        $memberships = $this->memberships->ofUser($userId, $this->companiesRead);
        foreach ([false, true] as $pinning) {
            foreach ($memberships as $membership) {
                $pinned = null !== $companyId && $membership->getCompany()->getId()->equals($companyId);
                if ($pinned === $pinning && $pinned !== $membership->isOpenedAtSignIn()) {
                    $membership->openAtSignIn($pinned);
                    $this->memberships->save($membership);
                }
            }
        }
    }
}
