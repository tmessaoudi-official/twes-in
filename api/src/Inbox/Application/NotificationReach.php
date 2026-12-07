<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

use App\Tenancy\Domain\Model\Role;

/**
 * Who among a company's members is told something that happens to the company itself (a member joining, its
 * subscription, support let in, its closing): its owners alone, its owners and admins, or every member. A kind of that
 * family declares the reach it has always had, and the company may widen or narrow it (`NotificationReachSettings`).
 * The owners are in every reach: no choice leaves them unaware of what happens to their company. Admins are the
 * members whose role is named admin; a company's own role is told only when every member is.
 */
enum NotificationReach: string
{
    case Owners = 'owners';
    case OwnersAndAdmins = 'owners_and_admins';
    case Everyone = 'everyone';

    /** The one rule both the centre, writing a member's row, and the preferences, offering its switch, follow. */
    public function reaches(string $roleName): bool
    {
        return match ($this) {
            self::Owners => Role::OWNER === $roleName,
            self::OwnersAndAdmins => Role::OWNER === $roleName || Role::ADMIN === $roleName,
            self::Everyone => true,
        };
    }
}
