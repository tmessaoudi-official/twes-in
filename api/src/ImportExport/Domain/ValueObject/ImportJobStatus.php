<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\ValueObject;

/**
 * Where a job for the import worker stands: a file to import, an import's undo, the restore of what one took, or a file
 * to write. Queued until the worker takes it, running while it does; then one of four ends, each said to the person with
 * its reason: done (the report says what was imported, taken back, put back or written, or what the preview or the
 * rejected rows would have done), refused (the person may no longer act there, the file cannot be read, or what it asks
 * can no longer be done), a proof of who is at the screen asked for, or failed (its worker stopped, or the run broke).
 */
enum ImportJobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Refused = 'refused';
    case StepUpRequired = 'step_up_required';
    case Failed = 'failed';

    public function ended(): bool
    {
        return !\in_array($this, [self::Queued, self::Running], true);
    }
}
