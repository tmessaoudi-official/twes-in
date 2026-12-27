<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasureReference;

/**
 * An expense, a draft as well as a recorded one, is no part's to erase: the vendor it names is switched off instead.
 */
final readonly class ExpenseErasureReferences implements DeclaresErasure
{
    public function steps(): array
    {
        return [];
    }

    public function references(): array
    {
        return [ErasureReference::archive('expense', 'vendor_id', 'vendor', 'An expense names the vendor it was spent with.')];
    }

    public function files(): array
    {
        return [];
    }
}
