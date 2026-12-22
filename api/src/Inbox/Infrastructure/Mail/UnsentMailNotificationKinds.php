<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Mail;

use App\Inbox\Application\DeclaresNotificationKinds;
use App\Inbox\Application\MailedApart;
use App\Inbox\Application\NotificationAudience;
use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationVariant;
use App\Inbox\Application\Unsent\TellOperatorsOfUnsentMail;
use App\Shared\Application\Telling\AccountMail;

/** A mail that never left is told by the bell alone: a mail about it would meet the same server, and fail in turn. */
final readonly class UnsentMailNotificationKinds implements DeclaresNotificationKinds
{
    public function notificationKinds(): array
    {
        return [new NotificationKind(
            TellOperatorsOfUnsentMail::MAIL_NOT_SENT,
            NotificationAudience::Platform,
            mailed: false,
            variant: new NotificationVariant('mail', array_column(AccountMail::cases(), 'value')),
            apart: MailedApart::None,
        )];
    }
}
