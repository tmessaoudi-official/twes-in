<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many notifications the centre returns at once is the operator's (app.inbox.page_size: NotificationCentre), within
 * bounds checked when the container is built: under ten a morning's notices do not fit, past two hundred the bell answers
 * slowly on a phone's connection.
 */
final class InboxPageBounds implements CompilerPassInterface
{
    public const string PAGE_SIZE = 'app.inbox.page_size';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::PAGE_SIZE, 10, 200);
    }
}
