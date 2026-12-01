<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use Symfony\Component\Uid\Uuid;

/**
 * The screen language a person holds as their own choice now, read when a change of it is handled rather than taken
 * from the change: two changes handled out of turn would otherwise leave the older one on the account. Null when the
 * person holds none, the company's or the platform's being in force.
 */
interface PersonalLanguage
{
    public function ownOf(Uuid $userId): ?string;
}
