<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Files\Application\Attachments;
use App\Files\Application\Files;
use App\Files\Infrastructure\Gd\GdPictures;
use App\Tenancy\Application\Company\CompanyLogo;
use Symfony\Component\Clock\MockClock;

/** The company logos of a unit test: stored in memory, none set until the test sets one. */
final class InMemoryCompanyLogos
{
    public static function make(): CompanyLogo
    {
        $clock = new MockClock();
        $files = new Files(new InMemoryFileStorage(), new InMemoryStoredFiles(), $clock);

        return new CompanyLogo(
            new Attachments($files, new InMemoryAttachments(), $clock, 1024, ['image/png'], 2),
            new InMemoryAuditTrail(),
            new FakeTransactions(),
            $files,
            new GdPictures(82),
        );
    }
}
