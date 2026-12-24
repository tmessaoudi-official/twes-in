<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Audit\Application\AuditTrail;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Module\Products\Application\Photo\LetRemovedPhotosGo;
use App\Module\Products\Application\Photo\ProductPhotoNotFound;
use App\Module\Products\Application\Photo\ProductPhotos;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * One racer puts back the removed photo `photo` of `product`, the other runs the pass letting removed photos go, kept a
 * minute: `first` says which acts first. That one acts in a unit of work that stays open `lingerMs` after it returns and
 * says so by taking the advisory lock `signal` inside it; the other acts only once PostgreSQL shows that lock held, so the
 * first holds what it locked whenever the second asks for it, whatever the machine's load. The restore answers
 * `restored` or `not_found`, the pass how many photos it let go.
 */
final class RestoreOrLetGoPhoto implements RaceStep
{
    /** The class id of the lock the first racer holds once it has acted; the race draws the object id. */
    private const int ACTED = 717703;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $first = Rows::text($arguments['first'] ?? null);
        $restores = (0 === $index) === ('restore' === $first);
        $signal = Rows::int($arguments['signal'] ?? null);
        $connection = $container->get('doctrine.dbal.default_connection');
        $act = $restores ? static fn (): string => self::restore($container, $arguments) : static fn (): int => self::letGo($container);
        if (0 === $index) {
            $linger = $arguments['lingerMs'] ?? null;

            return $container->get(Transactions::class)->run(static function () use ($connection, $act, $linger, $signal): int|string {
                $done = $act();
                $connection->executeQuery('SELECT pg_advisory_xact_lock(?, ?)', [self::ACTED, $signal]);
                usleep(1000 * (\is_int($linger) ? $linger : 0));

                return $done;
            });
        }
        $deadline = microtime(true) + 30.0;
        while (0 === Rows::int($connection->fetchOne(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND classid = ? AND objid = ? AND objsubid = 2 AND granted
               AND database = (SELECT oid FROM pg_database WHERE datname = current_database())",
            [self::ACTED, $signal],
        ))) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The first racer never said it had acted.');
            }
            usleep(10_000);
        }

        return $act();
    }

    /** @param array<string, mixed> $arguments */
    private static function restore(TestContainer $container, array $arguments): string
    {
        try {
            $container->get(ProductPhotos::class)->restore(
                RacerContext::company($container, $arguments),
                Uuid::fromString(Rows::text($arguments['product'] ?? null)),
                Uuid::fromString(Rows::text($arguments['photo'] ?? null)),
                null,
            );
        } catch (ProductPhotoNotFound) {
            return 'not_found';
        }

        return 'restored';
    }

    /** The hourly pass as an installation keeping a removed photo one minute runs it. */
    private static function letGo(TestContainer $container): int
    {
        return (new LetRemovedPhotosGo(
            $container->get(ProductPhotoRepository::class),
            $container->get(Files::class),
            $container->get(DeleteLeftBytes::class),
            $container->get(PassFailures::class),
            $container->get(AuditTrail::class),
            $container->get(Transactions::class),
            $container->get(ClockInterface::class),
            'PT1M',
        ))->handle();
    }
}
