<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\LetGo;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;

/**
 * A record let go during a long import is garbage only once PHP collects its cycles, and a booted worker has raised
 * PHP's own trigger far above what one file leaves behind: what was let go is collected as the import goes, not at its end.
 */
final class LetGoTest extends TestCase
{
    private LetGo $letGo;

    protected function setUp(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(\stdClass::class));
        $this->letGo = new LetGo($entityManager);
        gc_collect_cycles();
        // Switched off, PHP still buffers the roots and collects only when asked: as a worker whose trigger boot raised.
        gc_disable();
    }

    protected function tearDown(): void
    {
        gc_enable();
        gc_collect_cycles();
    }

    public function testWhatManyRecordsLeftBehindIsCollectedAsTheyAreLetGo(): void
    {
        self::cycles(LetGo::COLLECTED_PAST_ROOTS + 1);

        $this->letGo->detach(new \stdClass());

        self::assertLessThan(LetGo::COLLECTED_PAST_ROOTS, gc_status()['roots']);
    }

    public function testAFewRecordsLetGoAreNotCollectedOneByOne(): void
    {
        self::cycles(100);

        $this->letGo->detach(new \stdClass());

        self::assertGreaterThanOrEqual(100, gc_status()['roots']);
    }

    private static function cycles(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $record = new \stdClass();
            $record->self = $record;
            unset($record);
        }
    }
}
