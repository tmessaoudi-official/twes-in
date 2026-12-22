<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many queries and log records a request keeps for the profiler, in development, are the operator's
 * (app.debug.queries_kept, app.debug.logs_kept: BoundedDebugQueries, BoundedDebugLogs), within bounds checked when the
 * container is built: under a hundred a plain screen is cut short in the profiler, past twenty thousand an import runs out
 * of the memory these limits spare.
 */
final class DebugRecordsBounds implements CompilerPassInterface
{
    public const string QUERIES = 'app.debug.queries_kept';
    public const string LOGS = 'app.debug.logs_kept';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::QUERIES, 100, 20_000);
        ParameterBounds::whole($container, self::LOGS, 100, 20_000);
    }
}
