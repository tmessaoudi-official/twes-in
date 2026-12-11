<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Http;

use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use App\Shared\Infrastructure\Validation\ParameterListLimits;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many products the customer screen lists at once (app.customer_screen.shown: CustomerScreenProducts), checked
 * when the container is built: one at least; at most what one lookup by id may always name, since the screen then asks
 * the stock and the promotions of every product it lists in one question.
 */
final class CustomerScreenBounds implements CompilerPassInterface
{
    public const string SHOWN = 'app.customer_screen.shown';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::SHOWN, 1, ParameterListLimits::FLOORS[ListLimits::LOOKUP_IDS]);
    }
}
