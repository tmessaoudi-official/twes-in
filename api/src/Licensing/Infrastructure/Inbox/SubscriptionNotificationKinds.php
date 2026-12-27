<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Inbox;

use App\Inbox\Application\DeclaresNotificationKinds;
use App\Inbox\Application\NotificationAudience;
use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationReach;
use App\Inbox\Application\NotificationVariant;
use App\Licensing\Application\ManagePayments;
use App\Licensing\Application\ManageSubscriptions;
use App\Licensing\Application\TellLapsingSubscriptions;

/**
 * A payment declared tells the operators, who decide it; how it was decided tells the company's owners, the sentence
 * picked by the answer as the bell picks it. Terms an operator set or stopped tell the owners too, and so does the end
 * of what they paid for drawing near. Each is mailed as every notification is, its reader able to switch it off.
 */
final readonly class SubscriptionNotificationKinds implements DeclaresNotificationKinds
{
    public function notificationKinds(): array
    {
        return [
            new NotificationKind(ManagePayments::NOTIFICATION_DECLARED, NotificationAudience::Platform, amounts: ['amount']),
            new NotificationKind(ManagePayments::NOTIFICATION_WITHDRAWN, NotificationAudience::Platform, amounts: ['amount']),
            new NotificationKind(ManagePayments::NOTIFICATION_DECIDED, NotificationAudience::Company, reach: NotificationReach::Owners, amounts: ['amount'], variant: new NotificationVariant('decision', ['confirmed', 'refused'])),
            new NotificationKind(ManageSubscriptions::SET, NotificationAudience::Company, reach: NotificationReach::Owners),
            new NotificationKind(ManageSubscriptions::STOPPED, NotificationAudience::Company, reach: NotificationReach::Owners),
            new NotificationKind(TellLapsingSubscriptions::LAPSING, NotificationAudience::Company, reach: NotificationReach::Owners, days: ['covered_until', 'grace_until']),
        ];
    }
}
