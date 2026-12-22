<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use Symfony\Component\Uid\Uuid;

/**
 * The companies that would be left with no one to run them if this account went: those it is the only owner of, but
 * for a company closed down, which no one runs any more.
 * Answered by Tenancy, which holds the memberships.
 */
interface CompaniesOwnedAlone
{
    /**
     * Holds who belongs to each company this account owns until the transaction ends, so what `of` then answers stays
     * true until the account has gone: no other owner steps down or is removed in between.
     */
    public function hold(Uuid $userId): void;

    /** @return list<OwnedAlone> by name */
    public function of(Uuid $userId): array;
}
