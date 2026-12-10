<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Storage;

use App\Shared\Application\Storage\StorageFull;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use PHPUnit\Framework\TestCase;

/**
 * A file a request prepares and hands over (a download, an import's working copy) that could not be written says why:
 * the disk out of room in words, anything else a moment to wait, never the person's own file or a silent half.
 */
final class ScratchFilesTest extends TestCase
{
    public function testAPathIsANewEmptyFileInTheFolderAsked(): void
    {
        $folder = sys_get_temp_dir().'/twes-scratch-'.bin2hex(random_bytes(6));
        mkdir($folder);
        try {
            $path = (new ScratchFiles(0))->path('twes-test-', $folder);

            self::assertSame($folder, \dirname($path));
            self::assertSame(0, filesize($path));
            unlink($path);
        } finally {
            rmdir($folder);
        }
    }

    public function testAFileThatCouldNotBeWrittenForWantOfRoomIsSaidAsStorageFull(): void
    {
        $why = new \RuntimeException('The writer stopped.');

        $answer = (new ScratchFiles(\PHP_INT_MAX))->unprepared($why);

        self::assertInstanceOf(StorageFull::class, $answer);
        self::assertSame($why, $answer->getPrevious());
    }

    public function testAFileThatCouldNotBeWrittenWithRoomLeftIsAMomentToWait(): void
    {
        $why = new \RuntimeException('The writer stopped.');

        $answer = (new ScratchFiles(0))->unprepared($why);

        self::assertInstanceOf(Unavailable::class, $answer);
        self::assertSame(503, $answer->getStatusCode());
        self::assertSame('30', $answer->getHeaders()['Retry-After'] ?? null);
        self::assertSame($why, $answer->getPrevious());
        // Named, so a screen says the file could not be prepared rather than the server out of reach.
        $violations = $answer->getConstraintViolationList();
        self::assertCount(1, $violations);
        $violation = $violations->get(0);
        self::assertSame(DomainRule::WHOLE_REQUEST, $violation->getPropertyPath());
        self::assertSame(Unavailable::FILE, $violation->getCode());
    }
}
