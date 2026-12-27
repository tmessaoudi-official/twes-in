<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\CorrectLotDate;
use App\Module\Inventory\Application\KeepStock;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Racer 0 puts `lot`'s date right, to a day ahead; racer 1 releases it meanwhile, as the expired lot it read before. */
final class CorrectLotDateWhileReleasing implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        $lot = Uuid::fromString($text('lot'));

        return Signal::overlapping(
            $container, $index, Rows::int($arguments['signal'] ?? null),
            static fn (): bool => null === $container->get(CorrectLotDate::class)->correct($company, $lot, new \DateTimeImmutable($text('day')), Uuid::fromString($text('actor')))->getReleasedAt(),
            static fn (): bool => null !== $container->get(KeepStock::class)->release($company, $lot, Uuid::fromString($text('actor')))->getReleasedAt(),
        );
    }
}
