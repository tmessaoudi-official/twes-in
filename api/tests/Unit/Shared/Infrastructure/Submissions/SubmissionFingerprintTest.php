<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Submissions;

use App\Shared\Infrastructure\Submissions\Submissions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a submission asked is read before the route it goes to: a file PHP could not take has no content to read, and is
 * told by its name and what stopped it, so the route still refuses it in words.
 */
#[CoversClass(Submissions::class)]
final class SubmissionFingerprintTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function failures(): iterable
    {
        yield 'no room on the disk' => [\UPLOAD_ERR_CANT_WRITE];
        yield 'cut short on the way' => [\UPLOAD_ERR_PARTIAL];
        yield 'larger than PHP takes' => [\UPLOAD_ERR_INI_SIZE];
        yield 'no temporary folder' => [\UPLOAD_ERR_NO_TMP_DIR];
        yield 'stopped by an extension' => [\UPLOAD_ERR_EXTENSION];
    }

    #[DataProvider('failures')]
    public function testAFileTheServerCouldNotReceiveIsTakenByNameAndWhatStoppedIt(int $error): void
    {
        $asked = Submissions::fingerprintOf(self::sending('clients.csv', $error));

        self::assertSame($asked, Submissions::fingerprintOf(self::sending('clients.csv', $error)));
        self::assertNotSame($asked, Submissions::fingerprintOf(self::sending('fournisseurs.csv', $error)));
        self::assertNotSame($asked, Submissions::fingerprintOf(new Request(files: ['file' => new UploadedFile(__FILE__, 'clients.csv', null, \UPLOAD_ERR_OK, true)])));
    }

    /** As PHP hands a failed upload over: its name, its error, and no file. */
    private static function sending(string $name, int $error): Request
    {
        return new Request(files: ['file' => new UploadedFile('', $name, null, $error, true)]);
    }
}
