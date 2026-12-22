<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

/**
 * The mail saying the nightly run withdrew a deletion, waiting for the worker (routed async in messenger.yaml). The
 * account's id travels, not its address; the companies by their names as they were when it was withdrawn.
 */
final readonly class AccountDeletionKeptToMail
{
    /** @param list<string> $companies */
    public function __construct(public string $userId, public array $companies)
    {
    }
}
