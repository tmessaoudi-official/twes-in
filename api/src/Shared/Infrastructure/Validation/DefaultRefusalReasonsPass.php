<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Hands `DefaultRefusalReasons` to the validator's builder, which runs added loaders after the attribute loader and
 * which the metadata cache warmer builds from too. Decorating the metadata factory instead would miss the warmer, and
 * under debug that factory's id is the traceable validator's.
 */
final class DefaultRefusalReasonsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('validator.builder')) {
            throw new \LogicException('The validator is switched off: every resource refusal would lose its reason.');
        }
        $container->getDefinition('validator.builder')->addMethodCall('addLoader', [new Reference(DefaultRefusalReasons::class)]);
    }
}
