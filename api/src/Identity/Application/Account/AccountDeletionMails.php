<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use Symfony\Component\Uid\Uuid;

/**
 * Hands the mail saying when a deletion is final to the worker, inside the deletion's own transaction: the deletion is
 * stored whatever the mail server does, a deletion rolled back mails nothing, and the worker tries again, then keeps a
 * mail it gave up on in the failed queue, which the health check counts and `messenger:failed:retry` sends again.
 */
interface AccountDeletionMails
{
    /** @param int $days the days the platform gave before the deletion is final, as they were when it was asked */
    public function queue(Uuid $userId, int $days, \DateTimeImmutable $finalAt): void;
}
