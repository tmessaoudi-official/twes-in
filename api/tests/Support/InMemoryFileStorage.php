<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Files\Application\FileStorage;
use App\Files\Application\StoredFileMissing;

final class InMemoryFileStorage implements FileStorage
{
    /** @var array<string, string> the bytes by key */
    public array $contents = [];

    /** @var list<string> the keys whose deletion the storage fails */
    public array $undeletable = [];

    public function write(string $key, string $contents): void
    {
        if (\array_key_exists($key, $this->contents)) {
            throw new \LogicException(\sprintf('%s already holds a file.', $key));
        }
        $this->contents[$key] = $contents;
    }

    public function read(string $key): string
    {
        return $this->contents[$key] ?? throw new StoredFileMissing(\sprintf('No file is stored under %s.', $key));
    }

    public function delete(string $key): void
    {
        if (\in_array($key, $this->undeletable, true)) {
            throw new \RuntimeException(\sprintf('%s could not be deleted.', $key));
        }
        unset($this->contents[$key]);
    }

    public function foldersIn(string $prefix): iterable
    {
        $folders = [];
        foreach (array_keys($this->contents) as $key) {
            if (preg_match('~^'.preg_quote(rtrim($prefix, '/'), '~').'/([^/]+)/~', $key, $found)) {
                $folders[$found[1]] = $found[1];
            }
        }

        return array_values($folders);
    }

    public function keysUnder(string $prefix): iterable
    {
        foreach (array_keys($this->contents) as $key) {
            if (str_starts_with($key, rtrim($prefix, '/').'/')) {
                yield $key => new \DateTimeImmutable('@0');
            }
        }
    }
}
