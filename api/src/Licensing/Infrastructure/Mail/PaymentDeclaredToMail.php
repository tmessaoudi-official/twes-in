<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Mail;

/** A declared payment's mail to one operator, waiting for the worker (routed async in messenger.yaml); ids only. */
final readonly class PaymentDeclaredToMail
{
    public function __construct(public string $declarationId, public string $operatorId)
    {
    }
}
