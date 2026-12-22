<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Under how many bytes left a disk is read as out of room is the operator's (app.files.scratch_room_minimum:
 * ScratchFiles), within bounds checked when the container is built: under 16 MiB a full disk is told as a passing trouble
 * to try again, past 1 GiB any failed write on a healthy small disk is told as a full one.
 */
final class ScratchRoomBounds implements CompilerPassInterface
{
    public const string MINIMUM = 'app.files.scratch_room_minimum';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MINIMUM, 16_777_216, 1_073_741_824);
    }
}
