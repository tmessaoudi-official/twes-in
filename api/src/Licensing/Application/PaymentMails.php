<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Hands a payment's mails to the worker, inside the declaration's or the decision's own transaction: what was stored
 * stays stored whatever the mail server does, a change rolled back mails nothing, and the worker tries again, then keeps
 * a mail it gave up on in the failed queue, which the health check counts and `messenger:failed:retry` sends again.
 */
interface PaymentMails
{
    /** One operator told that a payment waits for a decision. */
    public function declared(Uuid $declarationId, Uuid $operatorId): void;

    /** @param ?\DateTimeImmutable $paidThrough the end of the covered time the decision gave, null when none was given */
    public function decided(Uuid $declarationId, Uuid $ownerId, ?\DateTimeImmutable $paidThrough): void;
}
