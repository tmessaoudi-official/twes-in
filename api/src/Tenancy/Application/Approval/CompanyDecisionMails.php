<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Approval;

use Symfony\Component\Uid\Uuid;

/**
 * Hands an operator's decision's mail to the worker, inside the decision's own transaction: the decision is stored
 * whatever the mail server does, one rolled back mails nothing, and the worker tries again, then keeps a mail it gave up
 * on in the failed queue, which the health check counts and `messenger:failed:retry` sends again.
 */
interface CompanyDecisionMails
{
    /** @param ?string $reason what the operator said when refusing or suspending, as they said it */
    public function queue(Uuid $companyId, Uuid $ownerId, CompanyDecision $decision, ?string $reason): void;
}
