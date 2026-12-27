<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Company;

use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\MembershipRepository;

/**
 * Says what the company switcher shows of a company, its name, its status and its logo, to each person who is a member of it. The
 * audit says it to that company's screens; a member may be working in another of their companies, or in none, and hears
 * only that one and their own channel: the switcher went on offering a company suspended or closed since, as it was.
 */
final readonly class CompanyChanges
{
    public const string KIND = 'company';

    public function __construct(private MembershipRepository $memberships, private LiveChanges $changes)
    {
    }

    public function said(Company $company, string $action): void
    {
        foreach ($this->memberships->ofCompany($company->getId()) as $membership) {
            $this->changes->stage(new LiveChange(self::KIND, $company->getId(), $action, null, null, forUserId: $membership->getUser()->getId()));
        }
    }
}
