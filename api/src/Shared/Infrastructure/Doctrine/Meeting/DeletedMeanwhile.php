<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Meeting;

/**
 * A record a write was about to name by its id alone was deleted between its read and its write: the write gives way,
 * and the same request sent again is told the record is gone.
 */
final class DeletedMeanwhile extends \RuntimeException
{
}
