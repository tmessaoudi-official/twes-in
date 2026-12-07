<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

/**
 * How a kind the notification centre does not mail reaches its reader instead, which « Mon compte › Notifications »
 * says where the e-mail switch would be: a person is never shown a mail that never leaves.
 */
enum MailedApart: string
{
    /** Its context sends a mail of its own, the only way to act on it, such as an invitation's link. */
    case OwnMail = 'own_mail';

    /**
     * The installation's script mails it to the alert address the installation was given, so it leaves even when the
     * application is down; nothing leaves while the installation has no mailer or no such address.
     */
    case AlertAddress = 'alert_address';

    /** Nothing mails it: the bell alone tells it. */
    case None = 'none';
}
