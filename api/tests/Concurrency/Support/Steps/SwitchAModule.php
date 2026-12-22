<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\ModuleRegistry\Application\ManageModules;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Application\Transactions;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/**
 * Racer i switches the module `keys[i]` of `company`, on for `on[i]` « 1 », and stays a moment before it commits, so the
 * other decides while this one's switch is not yet seen. Which modules are on is read first, as a request does.
 */
final class SwitchAModule implements RaceStep
{
    private const int LINGER_US = 500_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $container->get(ModuleStates::class)->enabledKeys($company->getId());
        $container->get(Transactions::class)->run(static function () use ($container, $index, $arguments, $company): void {
            $container->get(ManageModules::class)->switch($company, RacerContext::mine($arguments, 'keys', $index), '1' === RacerContext::mine($arguments, 'on', $index), null);
            usleep(self::LINGER_US);
        });

        return null;
    }
}
