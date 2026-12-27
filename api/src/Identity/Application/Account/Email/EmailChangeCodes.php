<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

use Symfony\Component\Uid\Uuid;

/**
 * Has the code of a change of address made and mailed, away from the request and with the change itself (the outbox): an
 * address that already has an account costs the request what any other does.
 */
interface EmailChangeCodes
{
    public function queue(Uuid $changeId): void;
}
