<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

/**
 * A change of address whose code the worker makes and mails (routed async in messenger.yaml). It carries the change's id
 * only: neither the address nor any code is written in the queue.
 */
final readonly class EmailChangeToMail
{
    public function __construct(public string $changeId)
    {
    }
}
