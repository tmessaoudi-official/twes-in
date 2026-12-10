<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Messenger;

use Symfony\Component\Uid\Uuid;

/** A file sent to be imported, for the worker to run: everything else it needs is on the job. */
final readonly class ImportToRun
{
    public function __construct(public Uuid $jobId)
    {
    }
}
