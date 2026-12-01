<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Submissions;

/**
 * The claim a request held was taken back by another attempt before its work began: its lock read free (a connection
 * lost and found again ends the session that held it). Its work is refused inside its transaction, so the key's write
 * is made once, by the attempt holding it now; the request answers that the key is being worked on (`SubmissionGuard`).
 */
final class SubmissionTakenBack extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The submission key this request held was taken back by another attempt before its work began.');
    }
}
