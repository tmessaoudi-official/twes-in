<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Scheduler;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The hour the accounts whose days have passed are deleted is the operator's (app.account.deletion_at:
 * FinalizeAccountDeletionsEveryNight), checked when the container is built: an hour no clock shows stopped the worker's
 * whole schedule at its start.
 */
final class AccountDeletionBounds implements CompilerPassInterface
{
    public const string AT = 'app.account.deletion_at';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::clock($container, self::AT);
    }
}
