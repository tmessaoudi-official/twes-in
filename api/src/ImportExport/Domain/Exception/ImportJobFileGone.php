<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\Exception;

/** A job whose file is no longer kept: it cannot be run, and ends as failed. */
final class ImportJobFileGone extends \RuntimeException
{
}
