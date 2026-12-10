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
 * How old a write's claim must be before SubmissionGuard takes it back as never made is the operator's
 * (app.long_request.max_seconds), within bounds checked when the container is built: a value shorter than the longest
 * request lets a retry make a running write a second time, so a minute, nginx's own default wait, is the floor; past a
 * quarter hour a lost write's key stays claimed that long. Work that grows with what a person chose runs on the import
 * worker, never inside a request.
 */
final class LongRequestBounds implements CompilerPassInterface
{
    public const string MAX_SECONDS = 'app.long_request.max_seconds';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MAX_SECONDS, 60, 900);
    }
}
