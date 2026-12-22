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
 * How large a file attached to a record or a product's photo may be is the operator's (app.files.upload_max_bytes:
 * Attachments; app.products.photo_max_bytes: ProductPhotos), within bounds checked when the container is built: past
 * 11 MiB the web server and PHP, both at 12 (infra/web/nginx.conf, infra/api/conf.d/10-app.ini), refuse the file first and
 * without a word of why; under 100 KiB no scan and no photo passes.
 */
final class UploadWeightBounds implements CompilerPassInterface
{
    public const string ATTACHMENT = 'app.files.upload_max_bytes';
    public const string PHOTO = 'app.products.photo_max_bytes';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::ATTACHMENT, 102_400, 11_534_336);
        ParameterBounds::whole($container, self::PHOTO, 102_400, 11_534_336);
    }
}
