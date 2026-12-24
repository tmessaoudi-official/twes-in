<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Application;

use App\Shared\Application\Storage\StorageFull;
use App\Shared\Application\Storage\StorageSilent;

/** Where a file's bytes live (docs/SPEC.md § 2 Files: Flysystem on a local volume, S3-compatible storage by configuration). */
interface FileStorage
{
    /**
     * @throws \LogicException when the key already holds a file: a stored file is never replaced
     * @throws StorageFull     when the disk has no room left for it, which the request says in words
     * @throws StorageSilent   when a bucket does not answer
     */
    public function write(string $key, string $contents): void;

    /**
     * @throws StoredFileMissing
     * @throws StorageSilent     when a bucket does not answer: the file may well be there
     */
    public function read(string $key): string;

    /**
     * Deletes the bytes under the key; bytes already gone are not an error, so a second pass changes nothing.
     *
     * @throws StorageSilent when a bucket does not answer
     */
    public function delete(string $key): void;

    /**
     * The names of the folders directly in the prefix, a folder left empty by the deletion of its files included where
     * the storage keeps one: which companies the storage holds bytes of, the ones whose rows are gone too.
     *
     * @return iterable<string>
     */
    public function foldersIn(string $prefix): iterable;

    /**
     * Every key stored under the prefix, at any depth, with when its bytes were written: what the data check holds the
     * file rows to.
     *
     * @return iterable<string, \DateTimeImmutable>
     */
    public function keysUnder(string $prefix): iterable;
}
