<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Member;

use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Tenancy\Domain\Model\Membership;

/**
 * Says a membership gained, lost or given another role, or its role another name, to the person it is of. The audit says it to that company's
 * screens; the person may be working in another of their companies, or in none, and hears only that one and their own
 * channel: the switcher went on offering a company they had been taken out of, and never the one they had joined.
 */
final readonly class MembershipChanges
{
    public const string KIND = 'membership';

    public function __construct(private LiveChanges $changes)
    {
    }

    public function said(Membership $membership, string $action): void
    {
        $this->changes->stage(new LiveChange(self::KIND, $membership->getId(), $action, null, null, forUserId: $membership->getUser()->getId()));
    }
}
