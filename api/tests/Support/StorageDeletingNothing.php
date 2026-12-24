<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Files\Application\FileStorage;

/** A storage that refuses every deletion, as a bucket key without that right or a folder turned read-only does. */
final class StorageDeletingNothing implements FileStorage
{
    /** @var list<string> the keys it was asked to delete */
    public array $asked = [];

    public function write(string $key, string $contents): void
    {
        throw new \LogicException('Nothing is stored here.');
    }

    public function read(string $key): string
    {
        throw new \LogicException('Nothing is read here.');
    }

    public function delete(string $key): void
    {
        $this->asked[] = $key;

        throw new \RuntimeException(\sprintf('%s could not be deleted.', $key));
    }

    public function foldersIn(string $prefix): iterable
    {
        return [];
    }

    public function keysUnder(string $prefix): iterable
    {
        return [];
    }
}
