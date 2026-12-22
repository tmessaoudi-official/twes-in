<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many files one record keeps is the operator's (app.files.attachments_per_subject: Attachments), within bounds
 * checked when the container is built: at none nothing is ever attached, and more than a hundred is no list a page can
 * show.
 */
final class AttachmentBounds implements CompilerPassInterface
{
    public const string PER_SUBJECT = 'app.files.attachments_per_subject';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::PER_SUBJECT, 1, 100);
    }
}
