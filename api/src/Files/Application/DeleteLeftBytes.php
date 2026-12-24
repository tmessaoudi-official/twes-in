<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Application;

use App\Shared\Application\Pass\PassFailures;

/**
 * Deletes the bytes of files whose records a pass has just let go for good. Their records are gone already, so what the
 * storage refuses is said and stops nothing: the hourly task removing the bytes no record names takes them.
 */
final readonly class DeleteLeftBytes
{
    public function __construct(private Files $files, private PassFailures $failures)
    {
    }

    /** @param list<string> $keys */
    public function under(array $keys): void
    {
        try {
            $this->files->deleteContents($keys);
        } catch (\Throwable $failure) {
            $this->failures->say($failure, 'Stored files whose records are gone could not all be deleted, and wait for the hourly task removing the bytes no record names: {reason}');
        }
    }
}
