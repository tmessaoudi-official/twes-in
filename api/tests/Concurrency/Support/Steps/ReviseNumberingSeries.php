<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Numbering\ManageNumberingSeries;
use App\Tenancy\Application\Numbering\NumberingChanges;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Two people give their own series of `series` the same format, `format`, at once. */
final class ReviseNumberingSeries implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $series = Uuid::fromString(RacerContext::mine($arguments, 'series', $index));
        $act = static fn (): string => $container->get(ManageNumberingSeries::class)
            ->revise($company, $series, new NumberingChanges(Rows::text($arguments['format'] ?? null), 1, 'yearly'), null)->getFormat();

        return Signal::overlapping($container, $index, Rows::int($arguments['signal'] ?? null), $act, $act);
    }
}
