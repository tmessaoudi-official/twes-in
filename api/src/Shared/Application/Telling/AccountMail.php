<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Telling;

/** What a mail to an account tells it, by which the operators read what never reached it. */
enum AccountMail: string
{
    case AccountDeletion = 'account_deletion';
    case AccountDeletionKept = 'account_deletion_kept';
    case CompanyDecision = 'company_decision';
    case Notification = 'notification';
    case SecurityNotice = 'security_notice';
}
