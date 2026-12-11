<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\AccountingExport\Infrastructure\Export;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The most days an accountant's file covers, both ends included (app.accounting_export.longest_days: PeriodAsked, for the
 * journals and the tax summary), checked when the container is built: a leap year's days at least, so a year's books
 * always come in one file; ten years at most, since the file is made of every document in it.
 */
final class JournalPeriodBounds implements CompilerPassInterface
{
    public const string LONGEST = 'app.accounting_export.longest_days';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::LONGEST, 366, 3_660);
    }
}
