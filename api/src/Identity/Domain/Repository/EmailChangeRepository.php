<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\EmailChange;
use Symfony\Component\Uid\Uuid;

interface EmailChangeRepository
{
    public function ofId(Uuid $id): ?EmailChange;

    /** The change an account asked for, over or not; read from the database, never from memory. */
    public function ofAccount(Uuid $userId): ?EmailChange;

    public function save(EmailChange $change): void;

    public function remove(EmailChange $change): void;

    /** Forgets every change past its time, whose address nobody confirmed; how many. */
    public function removeExpiredBefore(\DateTimeImmutable $moment): int;
}
