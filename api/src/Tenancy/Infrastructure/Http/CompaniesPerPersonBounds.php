<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many of a person's companies are read, for the switcher, the company pinned at sign-in and the notification
 * choices (app.companies.per_person: ListCompaniesOfUser, PinCompanyAtSignIn, NotificationPreferences), checked when
 * the container is built: ten at least, so an accountant's clients all show; a thousand at most, the switcher being a
 * menu, not a paginated list.
 */
final class CompaniesPerPersonBounds implements CompilerPassInterface
{
    public const string READ = 'app.companies.per_person';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::READ, 10, 1_000);
    }
}
