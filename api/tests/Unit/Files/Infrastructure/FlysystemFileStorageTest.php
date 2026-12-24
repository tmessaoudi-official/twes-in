<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Files\Infrastructure;

use App\Files\Application\StoredFileMissing;
use App\Files\Infrastructure\Flysystem\FilesystemFactory;
use App\Files\Infrastructure\Flysystem\FlysystemFileStorage;
use App\Shared\Application\Storage\StorageFull;
use App\Shared\Application\Storage\StorageSilent;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as LocalFiles;
use Symfony\Component\HttpClient\HttpClient;

final class FlysystemFileStorageTest extends TestCase
{
    private string $directory;
    private FlysystemFileStorage $storage;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/twes-files-'.bin2hex(random_bytes(6));
        $this->storage = new FlysystemFileStorage(new Filesystem(new LocalFilesystemAdapter($this->directory)));
    }

    protected function tearDown(): void
    {
        new LocalFiles()->remove($this->directory);
    }

    public function testWhatIsWrittenUnderAKeyIsReadBackByteForByte(): void
    {
        $bytes = "%PDF-1.7\n\x00\xff\xfe binary";

        $this->storage->write('companies/c1/f1', $bytes);

        self::assertFileExists($this->directory.'/companies/c1/f1');
        self::assertSame($bytes, $this->storage->read('companies/c1/f1'));
    }

    public function testAMissingKeyIsNamedAndAWrittenKeyIsNeverOverwritten(): void
    {
        try {
            $this->storage->read('companies/c1/absent');
            self::fail('a missing file was read');
        } catch (StoredFileMissing $missing) {
            self::assertStringContainsString('companies/c1/absent', $missing->getMessage());
        }

        $this->storage->write('companies/c1/f1', 'first');
        try {
            $this->storage->write('companies/c1/f1', 'second');
            self::fail('a stored file was overwritten');
        } catch (\LogicException $kept) {
            self::assertStringContainsString('companies/c1/f1 already holds a file', $kept->getMessage());
        }
        self::assertSame('first', $this->storage->read('companies/c1/f1'));
    }

    public function testTheFoldersDirectlyInAPrefixAreNamedAndNothingDeeper(): void
    {
        self::assertSame([], iterator_to_array($this->storage->foldersIn('companies'), false), 'nothing stored yet');
        $this->storage->write('companies/c1/f1', 'one');
        $this->storage->write('companies/c2/deeper/f2', 'two');
        $this->storage->write('companies/loose', 'no folder');

        $folders = iterator_to_array($this->storage->foldersIn('companies'), false);
        sort($folders);
        self::assertSame(['c1', 'c2'], $folders);
    }

    /**
     * /dev/full answers every write as a full disk does (ENOSPC), so a key linked to it is a disk that filled: the write
     * is said as storage full, which the request answers in words, never as an unknown failure.
     */
    public function testAWriteTheDiskHasNoRoomForIsSaidAsStorageFull(): void
    {
        new LocalFiles()->mkdir($this->directory.'/companies/c1');
        symlink('/dev/full', $this->directory.'/companies/c1/f1');

        try {
            $this->storage->write('companies/c1/f1', 'bytes');
            self::fail('a write the disk had no room for went through');
        } catch (StorageFull $full) {
            self::assertStringContainsString('companies/c1/f1', $full->getMessage());
        }
    }

    /**
     * A bucket that takes the call and never answers is said as a silent storage, for whoever stores one file after
     * another to stop at; a file asked of it is not said to be missing either.
     */
    public function testABucketThatNeverAnswersIsSaidAsSilent(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);
        $bucket = new FlysystemFileStorage(FilesystemFactory::create('s3', $this->directory, 'receipts', 'http://'.stream_socket_get_name($silent, false), 'eu-west-3', 'twes-access', 'twes-secret', true, HttpClient::create(), 0.2));

        foreach (['write' => static fn () => $bucket->write('companies/c1/f1', 'bytes'), 'read' => static fn () => $bucket->read('companies/c1/f1'), 'list' => static fn () => iterator_to_array($bucket->keysUnder('companies/c1/f1'))] as $asked => $ask) {
            $started = microtime(true);
            try {
                $ask();
                self::fail("the $asked was answered");
            } catch (StorageSilent $unanswered) {
                self::assertStringContainsString('companies/c1/f1', $unanswered->getMessage());
            }
            self::assertLessThan(5, microtime(true) - $started, "the $asked waits its bound, no more");
        }
        fclose($silent);
    }

    public function testAWriteFailingForAnyOtherReasonStaysThatFailure(): void
    {
        new LocalFiles()->mkdir($this->directory.'/companies');
        new LocalFiles()->dumpFile($this->directory.'/companies/c1', 'a file where the folder goes');

        $this->expectException(FilesystemException::class);
        $this->storage->write('companies/c1/f1', 'bytes');
    }
}
