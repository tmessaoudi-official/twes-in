<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many past payment declarations a company's subscription page shows, the latest first
 * (app.subscription.history_shown: CompanySubscriptionProvider), checked when the container is built: one at least, so
 * the last payment is always seen; 120 at most, ten years of monthly payments, the read held to what one answer carries.
 */
final class SubscriptionHistoryBounds implements CompilerPassInterface
{
    public const string SHOWN = 'app.subscription.history_shown';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::SHOWN, 1, 120);
    }
}
