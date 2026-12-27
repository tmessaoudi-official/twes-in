<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Session;

use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use Symfony\Component\Uid\Uuid;

/**
 * Says to a person's own open screens that what their session holds moved, whichever of their tabs or devices moved it:
 * each reads the session again. Said inside `Transactions::run()`, as every change is.
 */
final readonly class SessionChanges
{
    public const string KIND = 'session';
    /** A session of theirs is over: each screen asks whether its own still stands. */
    public const string ENDED = 'session.ended';
    /** The company a session works in is another one, or none. */
    public const string COMPANY = 'session.company_changed';
    /** A second factor was added, taken away or replaced, or a recovery code spent. */
    public const string FACTORS = 'session.factors_changed';
    /** The person goes by another name, which every screen of theirs shows. */
    public const string RENAMED = 'session.renamed';
    public const string EMAIL_CHANGED = 'session.email_changed';

    public function __construct(private LiveChanges $changes)
    {
    }

    public function said(Uuid $userId, string $action): void
    {
        $this->changes->stage(new LiveChange(self::KIND, null, $action, null, null, forUserId: $userId));
    }
}
