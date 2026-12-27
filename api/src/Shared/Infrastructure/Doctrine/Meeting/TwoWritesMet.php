<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Meeting;

use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Whether a failure is two writes meeting in the database, a moment rather than an error: a value both took that a unique
 * index holds once, a deadlock PostgreSQL broke by rolling one back, a lock waited on past the timeout, a record merged
 * away or deleted as another write was naming it, which a foreign key refuses, or changed in what that write was decided on. The one rolled back is settled when done
 * again, made or refused in words: a request answers so to be sent again (`BusyListener`), a job nobody sends again is
 * run again by its worker (`RunImportJob`).
 */
final class TwoWritesMet
{
    /** What met, found under whatever a use case wrapped it in; null when the failure is anything else. */
    public static function under(\Throwable $failure): ?\Throwable
    {
        for ($seen = $failure; null !== $seen; $seen = $seen->getPrevious()) {
            if ($seen instanceof UniqueConstraintViolationException || $seen instanceof DeadlockException || $seen instanceof LockWaitTimeoutException || $seen instanceof ForeignKeyConstraintViolationException || $seen instanceof MergedMeanwhile || $seen instanceof DeletedMeanwhile || $seen instanceof ChangedMeanwhile) {
                return $seen;
            }
        }

        return null;
    }
}
