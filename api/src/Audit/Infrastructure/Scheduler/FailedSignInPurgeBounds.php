<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Infrastructure\Scheduler;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How long a failed sign-in keeps its addresses and the hour their nightly purge runs are the operator's
 * (app.audit.failed_sign_in_months, app.audit.purge_at: PurgeFailedSignInAddressesEveryNight), checked when the container
 * is built: the database refuses to purge before twelve months, and a value under it left every night's purge failing in
 * the log alone; past five years an address is kept far longer than reading an attack back takes.
 */
final class FailedSignInPurgeBounds implements CompilerPassInterface
{
    public const string MONTHS = 'app.audit.failed_sign_in_months';
    public const string PURGE_AT = 'app.audit.purge_at';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MONTHS, 12, 60);
        ParameterBounds::clock($container, self::PURGE_AT);
    }
}
