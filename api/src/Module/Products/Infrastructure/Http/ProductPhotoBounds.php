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
 * How many photos a product has, how many megapixels each may hold and the sides of the two copies cut from it are the
 * operator's (app.products.photos_per_product, app.products.photo_*: ProductPhotos), within bounds checked when the
 * container is built. The megapixels stop at 24, whose decoding and turning upright take 192 MB of a worker's 256. The
 * small copy fits a list's line and the large one a page, so the two ranges do not meet: a side of none cut a picture of
 * one pixel. The weight of one is held with every upload's (UploadWeightBounds).
 */
final class ProductPhotoBounds implements CompilerPassInterface
{
    public const string PER_PRODUCT = 'app.products.photos_per_product';
    public const string MAX_MEGAPIXELS = 'app.products.photo_max_megapixels';
    public const string SMALL_SIDE = 'app.products.photo_small_side';
    public const string LARGE_SIDE = 'app.products.photo_large_side';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::PER_PRODUCT, 1, 50);
        ParameterBounds::whole($container, self::MAX_MEGAPIXELS, 1, 24);
        ParameterBounds::whole($container, self::SMALL_SIDE, 64, 480);
        ParameterBounds::whole($container, self::LARGE_SIDE, 481, 4_096);
    }
}
