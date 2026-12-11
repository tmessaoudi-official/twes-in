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
 * How many of a role's holders a refusal to delete it names, the rest counted (app.roles.named_holders: ManageRoles),
 * checked when the container is built: one at least, so the refusal says whom to move first; fifty at most, so it never
 * becomes a directory of the company.
 */
final class RoleHoldersBounds implements CompilerPassInterface
{
    public const string NAMED = 'app.roles.named_holders';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::NAMED, 1, 50);
    }
}
