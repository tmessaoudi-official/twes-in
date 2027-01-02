<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Reports\Infrastructure;

use App\Module\Reports\Application\ReportDocument;
use App\Module\Reports\Infrastructure\ApiPlatform\Resource\ReportDocumentsResource;
use PHPUnit\Framework\TestCase;

/** A row's documents are shown up to the operator's number, and one more read says there are more than those. */
final class ReportDocumentsResourceTest extends TestCase
{
    public function testTheDocumentsBeyondTheNumberShownAreSaidNotShown(): void
    {
        $resource = ReportDocumentsResource::of(self::documents(3), 2);

        self::assertTrue($resource->more);
        self::assertSame(['F-1', 'F-2'], array_column($resource->documents, 'number'));
    }

    public function testAsManyDocumentsAsShownHaveNoMore(): void
    {
        $resource = ReportDocumentsResource::of(self::documents(2), 2);

        self::assertFalse($resource->more);
        self::assertSame(['F-1', 'F-2'], array_column($resource->documents, 'number'));
    }

    /** @return list<ReportDocument> */
    private static function documents(int $count): array
    {
        return \array_map(static fn (int $n): ReportDocument => new ReportDocument('invoice', 'id-'.$n, 'F-'.$n, 'Client', '2026-09-21', '1.000'), range(1, $count));
    }
}
