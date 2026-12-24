<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Exception;

/** A document dated on or before the last closed day of the books, whichever document it is: `PeriodClosedListener` answers it. */
final class PeriodClosed extends \DomainException
{
}
