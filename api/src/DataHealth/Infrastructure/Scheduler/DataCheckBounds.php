<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\DataHealth\Infrastructure\Scheduler;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The hour the data checks run each night is the operator's (app.data_check.at: CheckDataEveryNight, and the passes that
 * follow it), checked when the container is built: an hour no clock shows stopped the worker's whole schedule at its start.
 */
final class DataCheckBounds implements CompilerPassInterface
{
    public const string AT = 'app.data_check.at';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::clock($container, self::AT);
    }
}
