<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

/** A product whose margin no receipt moved since its price was set, or none of whose prices followed its cost. */
final class NothingToReview extends \RuntimeException
{
    /** No margin waits to be settled: there is no price to adjust or keep. */
    public const string SETTLED = 'settled';
    /** No price followed the cost since it was last set: there is none to put back. */
    public const string NOT_RESTORABLE = 'not_restorable';

    /** @param self::SETTLED|self::NOT_RESTORABLE $reason the stable code the screen says in its own words */
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
