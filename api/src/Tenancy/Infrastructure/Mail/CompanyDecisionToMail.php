<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Mail;

use App\Shared\Application\Telling\AccountMail;
use App\Shared\Application\Telling\MailsAnAccount;

/**
 * An operator's decision's mail to one owner, waiting for the worker (routed async in messenger.yaml): ids, which
 * decision, and the reason as the operator gave it then.
 */
final readonly class CompanyDecisionToMail implements MailsAnAccount
{
    public function __construct(public string $companyId, public string $ownerId, public string $decision, public ?string $reason)
    {
    }

    public function mailedAccount(): string
    {
        return $this->ownerId;
    }

    public function accountMail(): AccountMail
    {
        return AccountMail::CompanyDecision;
    }
}
