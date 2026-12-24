<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Doctrine\DoctrinePassFailures;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/** An item of a pass that fails is never silent, whether its work is let go or was already committed. */
final class DoctrinePassFailuresTest extends KernelTestCase
{
    public function testWhatFailsIsSaidWithItsReason(): void
    {
        self::bootKernel();
        $logger = new BufferingLogger();
        $failures = new DoctrinePassFailures(static::getContainer()->get(EntityManagerInterface::class), static::getContainer()->get(ManagerRegistry::class), $logger);
        $failure = new \RuntimeException('no room');

        $failures->letGo($failure, 'Item {item} waits: {reason}', ['item' => 'a']);
        $failures->say($failure, 'Bytes wait: {reason}');

        self::assertSame([
            ['error', 'Item {item} waits: {reason}', ['item' => 'a', 'reason' => 'no room', 'exception' => $failure]],
            ['error', 'Bytes wait: {reason}', ['reason' => 'no room', 'exception' => $failure]],
        ], $logger->cleanLogs());
    }

    /** A write the database refuses outside any transaction of ours closes the manager with nobody to open it again. */
    public function testTheNextItemWritesThroughAManagerThatIsOpen(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $failures = new DoctrinePassFailures($manager, static::getContainer()->get(ManagerRegistry::class), new NullLogger());
        $manager->close();

        $failures->letGo(new \RuntimeException('refused'), 'Item waits: {reason}');

        self::assertTrue($manager->isOpen());
    }
}
