<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Recurring\Infrastructure\Scheduler;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * What one pass of the worker drafts for one recurring invoice at most (app.recurring.invoices_per_pass:
 * RunRecurringInvoices), the rest waiting for the next pass, checked when the container is built: from one, to a year
 * of daily occurrences missed while the worker was down.
 */
final class RecurringPassBounds implements CompilerPassInterface
{
    public const string PER_PASS = 'app.recurring.invoices_per_pass';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::PER_PASS, 1, 366);
    }
}
