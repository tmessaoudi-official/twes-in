<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Worker;

/**
 * Work handed to the worker that its person may no longer do when it runs: they left the company or lost the role, or
 * the company closed or its subscription lapsed meanwhile. The reason is one the screen words.
 */
final class NoLongerActing extends \DomainException
{
    /** No longer a member whose role grants it, or the company is gone or no longer open to its members. */
    public const string NOT_A_MEMBER = 'not_a_member';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(\sprintf('The work may no longer be done for its company (%s).', $reason));
    }
}
