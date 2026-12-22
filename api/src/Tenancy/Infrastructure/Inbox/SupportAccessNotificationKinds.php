<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Inbox;

use App\Inbox\Application\DeclaresNotificationKinds;
use App\Inbox\Application\NotificationAudience;
use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationReach;
use App\Inbox\Application\NotificationVariant;
use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Application\Support\TellGrantsEndedByTheInstallation;

/**
 * « Accès support » opened or closed early by one owner: told to the others, whose company it is as much. Closed by the
 * installation, it is told to them all, with why.
 */
final readonly class SupportAccessNotificationKinds implements DeclaresNotificationKinds
{
    public function notificationKinds(): array
    {
        return [
            new NotificationKind(ManageSupportAccess::GRANTED, NotificationAudience::Company, reach: NotificationReach::Owners, moments: ['until']),
            new NotificationKind(ManageSupportAccess::ENDED, NotificationAudience::Company, reach: NotificationReach::Owners, moments: ['until'], variant: new NotificationVariant(TellGrantsEndedByTheInstallation::CAUSE, [TellGrantsEndedByTheInstallation::INSTALLATION, TellGrantsEndedByTheInstallation::INSTALLATION_UNNAMED])),
        ];
    }
}
