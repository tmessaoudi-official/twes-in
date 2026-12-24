<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Storage;

/**
 * The files' storage, a bucket reached over the network, did not answer in the time it is given: nothing is known of the
 * file, neither kept nor missing. Whoever handles one file after another stops at a few of them, as each is waited for.
 */
final class StorageSilent extends \RuntimeException
{
}
