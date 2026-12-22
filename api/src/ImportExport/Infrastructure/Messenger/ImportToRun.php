<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Messenger;

use Symfony\Component\Uid\Uuid;

/**
 * A job for the import worker to run: a file to import, an import's undo, the restore of what one took, or a file to
 * write. Everything else it needs is on the job.
 */
final readonly class ImportToRun
{
    public function __construct(public Uuid $jobId)
    {
    }
}
