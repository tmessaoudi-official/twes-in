<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How long the code of a change of address works is the operator's (app.email_change.valid_for), within bounds checked
 * when the container is built: gone in a minute it expires before a slow mail arrives, and past a day the address typed,
 * perhaps someone else's, is kept for a change nobody finishes.
 */
final class EmailChangeBounds implements CompilerPassInterface
{
    public const string VALID_FOR = 'app.email_change.valid_for';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::duration($container, self::VALID_FOR, 300, 86_400, 'five minutes to a day (PT5M to PT24H)');
    }
}
