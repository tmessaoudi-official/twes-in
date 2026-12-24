<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

/** What becomes of the price a file leaves as it is when it moves the cost under it (PriceOnCostMove). */
enum PriceUnderCost
{
    /** What the company's setting asks: a file read in. */
    case AsAsked;

    /** Offered for review at most, never moved: an import undone, then restored, whose prices are written back themselves. */
    case Kept;

    /** Nothing: an import taken back puts the cost it had before back under the price. */
    case PutBack;
}
