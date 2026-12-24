<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Flysystem;

use App\Files\Application\FileStorage;
use App\Files\Application\StoredFileMissing;
use App\Shared\Application\Storage\StorageFull;
use App\Shared\Application\Storage\StorageSilent;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\FilesystemReader;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToReadFile;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/** A file's bytes on whatever Flysystem adapter the configuration names: a local volume by default. */
final readonly class FlysystemFileStorage implements FileStorage
{
    public function __construct(private FilesystemOperator $filesystem)
    {
    }

    public function write(string $key, string $contents): void
    {
        if ($this->answered($key, fn (): bool => $this->filesystem->fileExists($key))) {
            throw new \LogicException(\sprintf('%s already holds a file, and a stored file is never replaced.', $key));
        }
        try {
            $this->answered($key, fn () => $this->filesystem->write($key, $contents));
        } catch (FilesystemException $failed) {
            // A local adapter carries the system's own words: ENOSPC on a write that wrote nothing, PHP's « possibly out
            // of free disk space » on one cut short.
            if (StorageFull::saidIn($failed->getMessage())) {
                throw new StorageFull(\sprintf('The storage has no room left for %s.', $key), 0, $failed);
            }
            throw $failed;
        }
    }

    public function read(string $key): string
    {
        try {
            return $this->answered($key, fn (): string => $this->filesystem->read($key));
        } catch (UnableToReadFile $absent) {
            throw new StoredFileMissing(\sprintf('No file is stored under %s.', $key), 0, $absent);
        }
    }

    public function delete(string $key): void
    {
        // Flysystem's delete of an absent file succeeds on every adapter it ships.
        $this->answered($key, fn () => $this->filesystem->delete($key));
    }

    public function foldersIn(string $prefix): iterable
    {
        foreach ($this->listed($prefix, FilesystemReader::LIST_SHALLOW) as $item) {
            if ($item instanceof DirectoryAttributes) {
                yield basename($item->path());
            }
        }
    }

    public function keysUnder(string $prefix): iterable
    {
        foreach ($this->listed($prefix, FilesystemReader::LIST_DEEP) as $item) {
            if (!$item instanceof FileAttributes) {
                continue;
            }
            // Both adapters it ships for, a local volume and an S3 bucket, list a file with the moment it was written.
            $written = $item->lastModified() ?? throw new \UnexpectedValueException(\sprintf('The storage lists %s without when it was written.', $item->path()));

            yield $item->path() => new \DateTimeImmutable('@'.$written);
        }
    }

    /** @return iterable<StorageAttributes> a bucket is asked for its pages as they are read, so a silence comes at any of them */
    private function listed(string $prefix, bool $deep): iterable
    {
        try {
            foreach ($this->filesystem->listContents($prefix, $deep) as $item) {
                yield $item;
            }
        } catch (\Throwable $failed) {
            throw $this->saidSilent($prefix, $failed);
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function answered(string $key, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $failed) {
            throw $this->saidSilent($key, $failed);
        }
    }

    /**
     * A bucket that could not be reached, or did not answer in time, is said as such: the client's failure comes bare or
     * inside Flysystem's, depending on the call, and a file it says nothing of is neither missing nor refused. Any other
     * failure stays itself.
     */
    private function saidSilent(string $key, \Throwable $failed): \Throwable
    {
        for ($seen = $failed; null !== $seen; $seen = $seen->getPrevious()) {
            if ($seen instanceof TransportExceptionInterface) {
                return new StorageSilent(\sprintf('The storage did not answer for %s: %s', '' === $key ? 'its list' : $key, $seen->getMessage()), 0, $failed);
            }
        }

        return $failed;
    }
}
