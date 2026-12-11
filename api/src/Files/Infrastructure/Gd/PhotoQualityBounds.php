<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Gd;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The quality a photo's smaller pictures are written at (app.files.photo_quality: GdPictures), checked when the
 * container is built: below half, a label or a barcode in the photo blurs past reading; a hundred is the encoder's own
 * ceiling.
 */
final class PhotoQualityBounds implements CompilerPassInterface
{
    public const string QUALITY = 'app.files.photo_quality';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::QUALITY, 50, 100);
    }
}
