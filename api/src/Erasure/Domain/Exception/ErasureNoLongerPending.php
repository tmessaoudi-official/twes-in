<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Domain\Exception;

/**
 * An erasure that can no longer be undone, and why: its time is over, or it was undone already, which a second
 * « Annuler » (a retry after a lost answer) finds and must not call final.
 */
final class ErasureNoLongerPending extends \DomainException
{
    public const string FINAL = 'erasure_final';
    public const string UNDONE = 'erasure_undone';

    /** @param self::FINAL|self::UNDONE $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
