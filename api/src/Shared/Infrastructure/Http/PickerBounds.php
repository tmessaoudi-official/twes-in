<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many records a picker shows at once while a person types (app.pickers.shown: the product, customer and vendor
 * pickers of every form, the order's and the product's own), checked when the container is built: five at least, so
 * the right one can be told from its neighbours; a hundred at most, so an answer stays a few to read, not a list.
 */
final class PickerBounds implements CompilerPassInterface
{
    public const string SHOWN = 'app.pickers.shown';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::SHOWN, 5, 100);
    }
}
