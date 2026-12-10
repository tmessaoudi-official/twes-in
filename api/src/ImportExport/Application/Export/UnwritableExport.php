<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/** A printed export's file could not be written to the path it was given: the disk, not what it holds. */
final class UnwritableExport extends \RuntimeException
{
}
