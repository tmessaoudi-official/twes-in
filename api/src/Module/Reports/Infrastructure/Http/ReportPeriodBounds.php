<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The most days a report reads at once, both ends included (app.reports.longest_days: ReportRequest, for the screen and
 * for a report's file alike), checked when the container is built: a month at least, so every monthly report reads its
 * month; ten years at most, since a report reads documents one by one, and a longer span is an export of the books.
 */
final class ReportPeriodBounds implements CompilerPassInterface
{
    public const string LONGEST = 'app.reports.longest_days';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::LONGEST, 31, 3_660);
    }
}
