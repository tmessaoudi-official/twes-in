<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Application;

use App\Files\Domain\Model\StoredFile;
use App\Files\Domain\Repository\StoredFileRepository;
use App\Shared\Application\Storage\StorageSilent;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Keeps a company's files and gives their bytes back only while they are still the ones recorded. */
final readonly class Files
{
    public function __construct(private FileStorage $storage, private StoredFileRepository $records, private ClockInterface $clock)
    {
    }

    public function store(Company $company, string $originalName, string $mime, string $contents, ?Uuid $uploadedBy): StoredFile
    {
        $file = new StoredFile($company, $originalName, $mime, $contents, $uploadedBy, $this->clock->now());
        // The bytes first: bytes without a record are only unused, a record without its bytes would be served as missing.
        $this->storage->write($file->getStorageKey(), $contents);
        $this->records->save($file);

        return $file;
    }

    /**
     * Deletes the records of the company's files with these ids, and says where their bytes are, for deleteContents() to
     * delete once the records are gone for good: bytes without a record are only unused.
     *
     * @param list<Uuid> $ids
     *
     * @return list<string> their storage keys
     */
    public function forget(Uuid $companyId, array $ids): array
    {
        $keys = [];
        foreach ($this->records->ofIdsInCompany($ids, $companyId) as $file) {
            $keys[] = $file->getStorageKey();
            $this->records->remove($file);
        }

        return $keys;
    }

    /** The company's file with this id; null when it has none such, another company's being none of its own. */
    public function ofIdInCompany(Uuid $companyId, Uuid $id): ?StoredFile
    {
        return $this->records->ofIdsInCompany([$id], $companyId)[0] ?? null;
    }

    /**
     * Where the bytes of every file the company keeps are, for deleteContents() once the company itself is gone.
     *
     * @return list<string>
     */
    public function storageKeysOf(Uuid $companyId): array
    {
        return $this->records->storageKeysOfCompany($companyId);
    }

    /**
     * Every one of them is tried, and the first failure said once they were: their records are already gone, so what the
     * storage kept waits for the hourly task that removes the bytes no record names. A storage that does not answer is
     * asked no more, each of thousands of files being waited for in turn.
     *
     * @param list<string> $keys
     */
    public function deleteContents(array $keys): void
    {
        $failure = null;
        foreach ($keys as $key) {
            try {
                $this->storage->delete($key);
            } catch (\Throwable $refused) {
                $failure ??= $refused;
                if ($refused instanceof StorageSilent) {
                    break;
                }
            }
        }
        if (null !== $failure) {
            throw $failure;
        }
    }

    /** How many bytes the company keeps in files: what its storage holds for it, whatever kept them. */
    public function bytesUsed(Company $company): int
    {
        return $this->records->bytesOfCompany($company->getId());
    }

    /**
     * @throws StoredFileMissing
     * @throws StoredFileCorrupted
     */
    public function contents(StoredFile $file): string
    {
        $contents = $this->storage->read($file->getStorageKey());
        if (!$file->matches($contents)) {
            throw new StoredFileCorrupted(\sprintf('The file %s no longer matches the bytes recorded for it.', $file->getId()->toRfc4122()));
        }

        return $contents;
    }
}
