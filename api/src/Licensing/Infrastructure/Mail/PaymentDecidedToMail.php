<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Mail;

/**
 * A decision's mail to one owner, waiting for the worker (routed async in messenger.yaml): ids, and the end of the
 * covered time as the decision gave it, an ATOM moment, since the subscription may move again before the mail leaves.
 */
final readonly class PaymentDecidedToMail
{
    public function __construct(public string $declarationId, public string $ownerId, public ?string $paidThrough)
    {
    }
}
