<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use Symfony\Component\Uid\Uuid;

/**
 * Hands a deletion's mails to the worker, the one saying when it is final and the one saying the nightly run withdrew
 * it, inside the change's own transaction: the change is stored whatever the mail server does, one rolled back mails
 * nothing, and the worker tries again, then keeps a mail it gave up on in the failed queue, which the health check
 * counts and `messenger:failed:retry` sends again.
 */
interface AccountDeletionMails
{
    /** @param int $days the days the platform gave before the deletion is final, as they were when it was asked */
    public function queue(Uuid $userId, int $days, \DateTimeImmutable $finalAt): void;

    /** @param list<string> $companies the names of the companies the person has become the only owner of */
    public function queueKept(Uuid $userId, array $companies): void;
}
