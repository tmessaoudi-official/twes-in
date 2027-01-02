<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Application\RemovedFiles\ReadRemovedFiles;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A file put back on its record answers a route of its own, and « Récemment supprimés » offers it only when an owner
 * declares that route: a record whose file can be put back but that no owner declares keeps its files out of the bin,
 * unsaid. So every restore route of a file is named by exactly one owner, and every route an owner names exists.
 * A removal of whole records has its own route and its own list, so it is the one restore left out.
 */
final class RemovedFileRoutesTest extends KernelTestCase
{
    private const array NOT_A_FILE = ['api_record_removal_restore'];

    public function testEveryFileRestoreRouteIsDeclaredByOneOwner(): void
    {
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $restores = array_values(array_filter(
            array_keys($router->getRouteCollection()->all()),
            static fn (string $name): bool => str_ends_with($name, '_restore') && !\in_array($name, self::NOT_A_FILE, true),
        ));
        sort($restores);
        self::assertGreaterThanOrEqual(4, \count($restores), 'the restore routes of files are found');

        $read = static::getContainer()->get(ReadRemovedFiles::class);
        self::assertInstanceOf(ReadRemovedFiles::class, $read);
        $declared = \array_map(static fn (DeclaresRemovedFiles $owner): string => $owner->restoreRoute(), $read->owners());
        self::assertSame(array_unique($declared), $declared, 'no two owners declare one restore route');
        sort($declared);

        self::assertSame($restores, $declared, 'every restore route of a file is declared by an owner of removed files, and every declared one exists');
    }
}
