<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many of a product's cost changes its history shows, the latest first (app.products.cost_history_shown:
 * ManageProducts), checked when the container is built: ten at least, so a price war of a season still shows its start;
 * a thousand at most, the read held to what one answer carries.
 */
final class CostHistoryBounds implements CompilerPassInterface
{
    public const string SHOWN = 'app.products.cost_history_shown';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::SHOWN, 10, 1_000);
    }
}
