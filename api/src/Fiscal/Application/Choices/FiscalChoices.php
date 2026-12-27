<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Choices;

use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Tenancy\Domain\Model\Company;

/**
 * What a company chose where its preset leaves a fiscal answer open (accountant packet Q16 and Q2), read once a request
 * however many of its drafts ask: a page of documents costs the same whatever its rows.
 */
interface FiscalChoices
{
    public function vatRoundingPoint(Company $company): RoundingPoint;

    public function taxBasis(Company $company): TaxBasis;

    public function stampOnCorrection(Company $company): StampOnCorrection;
}
