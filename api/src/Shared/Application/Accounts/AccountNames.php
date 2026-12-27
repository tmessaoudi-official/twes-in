<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Accounts;

use Symfony\Component\Uid\Uuid;

/** Who did something, by the name the person goes by, for a page that keeps only their account's id. */
interface AccountNames
{
    /**
     * @param list<Uuid> $userIds
     *
     * @return array<string, string> each name by its account's id; an account gone since is absent
     */
    public function namesOf(array $userIds): array;
}
