<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Spreadsheet;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * What an imported workbook's parts may inflate to is the operator's (app.import.max_inflated_bytes: OpenSpoutReader),
 * within bounds checked when the container is built: under 16 MiB a file of the most rows an import takes is refused as
 * too large, past 512 MiB a few kilobytes of zip keep the worker reading long after its import should have ended.
 */
final class InflatedWorkbookBounds implements CompilerPassInterface
{
    public const string MOST = 'app.import.max_inflated_bytes';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MOST, 16_777_216, 536_870_912);
    }
}
