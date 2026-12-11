<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxUse;

/**
 * A change of regime read both ways: what it will refuse (the families it leaves out that the one in force does not)
 * and what it will issue without a tax (the families it allows that the one in force left out).
 */
final readonly class RegimeChange
{
    public function __construct(public TaxUses $refused, public TaxUses $lacking)
    {
    }
}
