<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

/**
 * A deletion's mail waiting for the worker (routed async in messenger.yaml). The account's id travels, not its address;
 * the days and the final moment as they were decided, `finalAt` as an ATOM moment.
 */
final readonly class AccountDeletionToMail
{
    public function __construct(public string $userId, public int $days, public string $finalAt)
    {
    }
}
