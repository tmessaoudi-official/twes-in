<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Meeting;

/**
 * A record a write was about to name was merged into another between its read and its write (`NothingUnderAnAlias`):
 * the write gives way, and the same request sent again finds the record kept.
 */
final class MergedMeanwhile extends \RuntimeException
{
}
