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
 * How long a browser keeps a product photo's pictures without asking again (app.products.photo_cache_max_age, in
 * seconds), checked when the container is built: from 0, every picture asked again whenever it is shown, to a year,
 * the shipped value, since a picture never changes under its id.
 */
final class PhotoCacheBounds implements CompilerPassInterface
{
    public const string MAX_AGE = 'app.products.photo_cache_max_age';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MAX_AGE, 0, 31_536_000);
    }
}
