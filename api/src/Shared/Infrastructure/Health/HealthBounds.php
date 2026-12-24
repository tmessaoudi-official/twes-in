<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * How long a message due for the worker may wait before /api/health/deep fails is the operator's
 * (app.health.oldest_waiting_seconds: DeepHealth), within bounds checked when the container is built: under a minute the
 * monitor alerts on a worker busy with one message, past an hour a stopped worker (no reminder, no mail, no sandbox
 * swept) goes unseen for that long. So is how long an import or a demo's build may wait its turn behind another still
 * running (app.health.behind_a_job_seconds: DoctrineDeepHealthReader): under ten minutes one long file ahead alerts, past
 * a day a job that never ends does not. The share of the disk that must stay free (app.health.disk_free_minimum) is the
 * operator's too, from none, which never fails, to nine tenths, past which a healthy disk always does.
 */
final class HealthBounds implements CompilerPassInterface
{
    public const string OLDEST_WAITING_SECONDS = 'app.health.oldest_waiting_seconds';
    public const string BEHIND_A_JOB_SECONDS = 'app.health.behind_a_job_seconds';
    public const string DISK_FREE_MINIMUM = 'app.health.disk_free_minimum';
    /** How much of the build /api/health says to anyone: `full` (version, commit, mode, deployment) or `version` (the release alone). */
    public const string PUBLIC_BUILD = 'app.health.public_build';
    public const string PUBLIC_BUILD_FULL = 'full';
    public const string PUBLIC_BUILD_VERSION = 'version';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::OLDEST_WAITING_SECONDS, 60, 3_600);
        ParameterBounds::whole($container, self::BEHIND_A_JOB_SECONDS, 600, 86_400);
        ParameterBounds::share($container, self::DISK_FREE_MINIMUM, 0.0, 0.9);
        if (!\in_array($container->getParameter(self::PUBLIC_BUILD), [self::PUBLIC_BUILD_FULL, self::PUBLIC_BUILD_VERSION], true)) {
            throw new InvalidArgumentException(\sprintf('%s is « %s » or « %s »; %s is not.', self::PUBLIC_BUILD, self::PUBLIC_BUILD_FULL, self::PUBLIC_BUILD_VERSION, json_encode($container->getParameter(self::PUBLIC_BUILD))));
        }
    }
}
