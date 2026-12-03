<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * A context that copied an account's name beside its id onto a record of its own (who received a purchase's goods). When
 * the account is deleted, the name is kept only where an issued document printed it; everywhere else the context
 * forgets it, in the transaction deleting the account, and keeps the id, which names no one any more.
 */
#[AutoconfigureTag(self::TAG)]
interface KeepsAccountNames
{
    public const string TAG = 'app.identity.account_names';

    /** Forgets the account's name wherever this context kept it outside an issued document; the id stays. */
    public function forgetNameOf(Uuid $userId): void;
}
