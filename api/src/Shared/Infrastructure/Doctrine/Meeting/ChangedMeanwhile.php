<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Meeting;

/**
 * What a write was decided on was changed between its read and its write, by someone the write then waited for: the write
 * gives way, and the same request sent again is decided on the record as it is now.
 */
final class ChangedMeanwhile extends \RuntimeException
{
}
