<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Scheduler;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How long a file sent to be imported is kept as a job, with what came of it, is the operator's
 * (app.imports.jobs_kept_for), within bounds checked when the container is built: under an hour a person could find
 * their job gone before reading its report, and past thirty days a report's refused values, a person's name among
 * them, are kept for no one.
 */
final class ImportJobBounds implements CompilerPassInterface
{
    public const string KEPT_FOR = 'app.imports.jobs_kept_for';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::duration($container, self::KEPT_FOR, 3_600, 30 * 86_400, 'an hour to thirty days (PT1H to P30D)');
    }
}
